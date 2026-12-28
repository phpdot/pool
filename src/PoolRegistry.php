<?php

declare(strict_types=1);

/**
 * Named-pool facade: config blocks to pools, borrowed connections to coroutine
 * scopes.
 *
 * A pool name maps to a configuration block — `database` reads the
 * `config/database.php` section, `redis.cache` reads the `pools.cache` block of
 * `config/redis.php`. The block's `pool` key sizes the pool; everything else in
 * the block hydrates the connector's own configuration DTO, discovered from the
 * connector's first constructor parameter. The registry lives as long as the
 * worker (#[Singleton]; PoolStart builds it as the worker starts, PoolDrain
 * drains it as the worker exits), so every request of a worker borrows from the
 * same pools. Pools are built on first use and self-initialise on first borrow.
 *
 * Outside a coroutine — CLI, boot, migrations — `connection()` hands a
 * dedicated, unpooled connection whose `release()` closes it, so the same call
 * shape works everywhere.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Pool;

use PHPdot\Config\Configuration;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Contracts\Logs\CurrentWorkInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Pool\ConnectorInterface;
use PHPdot\Pool\Exception\PoolException;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionNamedType;
use SplObjectStorage;
use Swoole\Coroutine;
use Throwable;

#[Singleton]
final class PoolRegistry
{
    /**
     * @var array<string, Pool>
     */
    private array $pools = [];

    /**
     * @var array<string, int> The most connections each built pool may have
     */
    private array $most = [];

    /**
     * @var array<string, ConnectorInterface>
     */
    private array $connectors = [];

    /**
     * Connectors behind the dedicated connections handed out outside a
     * coroutine, keyed by the connection instance.
     *
     * @var SplObjectStorage<object, ConnectorInterface>
     */
    private readonly SplObjectStorage $dedicated;

    /**
     * Shared by every pool, so a wait that runs out in one tells what its holders have and wait for in the others.
     */
    private readonly Holdings $holdings;

    /**
     * Set by drainAll(): the worker is exiting, so a pool built from now on starts drained.
     */
    private bool $draining = false;

    /**
     * The server and worker the pools are in, for what is told of them; empty outside a server.
     *
     * @var array{node?: string, worker?: int}
     */
    private array $place = [];

    /**
     * Wire the registry to the application's configuration and container.
     *
     * @param Configuration $config Reads each pool's block from its own section
     * @param ContainerInterface $container Resolves the connector's secondary collaborators
     */
    public function __construct(
        private readonly Configuration $config,
        private readonly ContainerInterface $container,
    ) {
        $this->dedicated = new SplObjectStorage();
        $this->holdings = new Holdings($this->currentWork(...));
    }

    /**
     * The coroutine that asks now, or null outside one, where each connection is dedicated and not pooled. A client
     * that takes a connection for each command asks this: with dedicated ones it would open and close one every time,
     * and with pooled ones it must know who holds one already.
     */
    public function coroutine(): int|null
    {
        $coroutine = Coroutine::getCid();

        return $coroutine < 0 ? null : $coroutine;
    }

    /**
     * A connection from the named pool — borrowed inside a coroutine, dedicated
     * outside one.
     *
     * @param string $name The pool name: a section, or "section.pool" for a
     *                     multi-pool client's `pools` sub-block
     * @param class-string<ConnectorInterface>|ConnectorFactory $connector The client package's connector, or the
     *                                                                     factory that builds it from its own block
     *
     * @throws PoolException When the named block is missing or malformed
     *
     * @return object The borrowed or dedicated connection
     */
    public function connection(string $name, string|ConnectorFactory $connector): object
    {
        if ($this->coroutine() === null) {
            $instance = $this->connector($name, $connector);
            $connection = $instance->connect();
            $this->dedicated[$connection] = $instance;

            return $connection;
        }

        return $this->pool($name, $connector)->borrow();
    }

    /**
     * Return a connection handed out by `connection()`: pooled inside a
     * coroutine, closed when it was dedicated.
     *
     * @param string $name The pool name the connection came from
     * @param class-string<ConnectorInterface>|ConnectorFactory $connector The connector it was resolved with
     * @param object $connection The connection to return
     *
     * @return void
     */
    public function release(string $name, string|ConnectorFactory $connector, object $connection): void
    {
        if (isset($this->dedicated[$connection])) {
            $instance = $this->dedicated[$connection];
            unset($this->dedicated[$connection]);

            try {
                $instance->close($connection);
            } catch (Throwable) {
            }

            return;
        }

        $this->pool($name, $connector)->release($connection);
    }

    /**
     * The named pool, built lazily on first use and reused thereafter.
     *
     * @param string $name The pool name
     * @param class-string<ConnectorInterface>|ConnectorFactory $connector The client package's connector, or its factory
     *
     * @return Pool
     */
    public function pool(string $name, string|ConnectorFactory $connector): Pool
    {
        if (isset($this->pools[$name])) {
            return $this->pools[$name];
        }

        $block = $connector instanceof ConnectorFactory ? $connector->block : $this->block($name);
        $sizing = $block['pool'] ?? [];
        $poolSettings = is_array($sizing) ? $sizing : [];

        $config = $this->poolConfig($this->stringKeys($poolSettings));
        $this->most[$name] = $config->maxConnections;
        $pool = $this->pools[$name] = new Pool(
            $this->connector($name, $connector),
            $config,
            $name,
            $this->holdings,
            $this->tell(...),
        );

        if ($this->draining) {
            $pool->drain();
        }

        return $pool;
    }

    /**
     * Say which worker of which server the pools are in.
     */
    public function standsIn(string $node, int $worker): void
    {
        $this->place = ['node' => $node, 'worker' => $worker];
    }

    /**
     * What each built pool carries now, and the longest anybody waited for it since this was last asked. One reader
     * only: asking begins the next stretch.
     *
     * @return array<string, array{in_use: int, idle: int, waiting: int, longest_wait: float, open: int, max: int, timeouts: int}>
     */
    public function numbers(): array
    {
        $numbers = [];

        foreach ($this->pools as $name => $pool) {
            $stats = $pool->stats();
            $numbers[$name] = [
                'in_use' => $stats->active,
                'idle' => $stats->idle,
                'waiting' => $stats->waitingCount,
                'longest_wait' => round($pool->takeLongestWait(), 4),
                'open' => $stats->total,
                'max' => $this->most[$name],
                'timeouts' => $stats->timeoutCount,
            ];
        }

        return $numbers;
    }

    /**
     * Stop every built pool's maintenance timers, keeping all of them
     * borrowable — the worker-exit drain call. A pool is never closed: closing
     * kicks coroutines parked in `borrow()` and surfaces as request failures.
     *
     * @return void
     */
    public function suspendAll(): void
    {
        foreach ($this->pools as $pool) {
            $pool->suspendTimers();
        }
    }

    /**
     * The worker-exit drain: stop every built pool's timers AND its
     * validation — a parked liveness ping on release holds the worker drain
     * open past every deadline, and closing answers instantly. Pools stay
     * borrowable: a borrower still finishing work gets a fresh connection.
     * A pool first built after the drain is drained as it is built.
     *
     * @return void
     */
    public function drainAll(): void
    {
        $this->draining = true;

        foreach ($this->pools as $pool) {
            $pool->drain();
        }
    }

    /**
     * Write that connections of a pool were waited for too long, when the application traces its work.
     */
    private function tell(LongWait $wait): void
    {
        $tracer = $this->container->has(TracerInterface::class) ? $this->container->get(TracerInterface::class) : null;

        if (!$tracer instanceof TracerInterface) {
            return;
        }

        $tracer->channel('pool')->warning('pool.waited_long', [
            'pool' => $wait->pool,
            ...$this->place,
            'pid' => (int) getmypid(),
            'at' => $wait->at,
            'waited' => round($wait->waited, 3),
            'crossed' => $wait->crossed,
            'waiting' => $wait->waiting,
            'open' => $wait->total,
            'max' => $wait->max,
            'holders' => $wait->holders,
            'waiters' => $wait->waiters,
        ]);
    }

    /**
     * What the current coroutine runs, when the application traces its work.
     */
    private function currentWork(): string|null
    {
        $work = $this->container->has(CurrentWorkInterface::class) ? $this->container->get(CurrentWorkInterface::class) : null;

        return $work instanceof CurrentWorkInterface ? $work->currentWork() : null;
    }

    /**
     * The pool name's configuration block: the section itself for a plain
     * name, the `pools.<name>` sub-block for a dotted one.
     *
     * @param string $name The pool name
     *
     * @throws PoolException When the section or sub-block does not exist
     *
     * @return array<string, mixed> The block, with the `pool` sizing key still in place
     */
    private function block(string $name): array
    {
        $parts = explode('.', $name, 2);
        $data = $this->config->section($parts[0]);

        if (count($parts) === 1) {
            if ($data === []) {
                throw new PoolException("Pool '{$name}' has no config/{$parts[0]}.php section");
            }

            return $data;
        }

        $pools = $data['pools'] ?? null;

        if (!is_array($pools) || !is_array($pools[$parts[1]] ?? null)) {
            throw new PoolException("Pool '{$name}' has no pools.{$parts[1]} block in config/{$parts[0]}.php");
        }

        /**
         * @var array<string, mixed> $sub
         */
        $sub = $pools[$parts[1]];

        return $sub;
    }

    /**
     * Build the client's connector: its first constructor parameter hydrates
     * from the block's non-pool keys, every later parameter resolves from the
     * container or takes its declared default.
     *
     * A factory's connector is built by its own closure from its own block instead.
     *
     * @param string $name The pool name, for the block lookup
     * @param class-string<ConnectorInterface>|ConnectorFactory $connector The connector class, or its factory
     *
     * @throws PoolException When the connector cannot be built from the block
     *
     * @return ConnectorInterface
     */
    private function connector(string $name, string|ConnectorFactory $connector): ConnectorInterface
    {
        if (isset($this->connectors[$name])) {
            return $this->connectors[$name];
        }

        if ($connector instanceof ConnectorFactory) {
            $block = $connector->block;
            unset($block['pool']);

            return $this->connectors[$name] = ($connector->build)($block, $this->container);
        }

        $block = $this->block($name);
        unset($block['pool']);

        $reflection = new ReflectionClass($connector);
        $constructor = $reflection->getConstructor();

        if ($constructor === null) {
            return $reflection->newInstance();
        }

        $args = [];

        foreach ($constructor->getParameters() as $index => $parameter) {
            $type = $parameter->getType();
            $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;

            if ($index === 0 && $typeName !== null && class_exists($typeName)) {
                $args[] = $this->config->dtoFromArray($block, $typeName, "pool '{$name}'");

                continue;
            }

            if ($typeName !== null && (class_exists($typeName) || interface_exists($typeName)) && $this->container->has($typeName)) {
                $args[] = $this->container->get($typeName);

                continue;
            }

            if ($parameter->isDefaultValueAvailable()) {
                $args[] = $parameter->getDefaultValue();

                continue;
            }

            throw new PoolException(
                "Connector {$connector} parameter \${$parameter->getName()} cannot be resolved for pool '{$name}'",
            );
        }

        return $this->connectors[$name] = $reflection->newInstanceArgs($args);
    }

    /**
     * A `pool` sizing block onto a PoolConfig, by full or shorthand keys. The application's own `pool` section
     * (config/pool.php) gives every pool its defaults; a pool's own key overrides one.
     *
     * @param array<string, mixed> $own The `pool` key's value
     *
     * @return PoolConfig
     */
    private function poolConfig(array $own): PoolConfig
    {
        $defaults = $this->stringKeys($this->config->section('pool'));
        $pool = $own + $defaults;
        $max = $this->int($own, 'max', 'maxConnections') ?? $this->int($defaults, 'max', 'maxConnections') ?? 10;

        /**
         * A pool whose own block caps it below the shared minimum (a client that serialises through one connection)
         * keeps that cap: the shared minimum is lowered to it, never refused.
         */
        $min = $this->int($own, 'min', 'minConnections') ?? min($this->int($defaults, 'min', 'minConnections') ?? 2, $max);

        return new PoolConfig(
            minConnections: $min,
            maxConnections: $max,
            borrowTimeout: $this->float($pool, 'borrowTimeout', 3.0),
            maxIdleTime: $this->float($pool, 'maxIdleTime', 300.0),
            idleCheckInterval: $this->float($pool, 'idleCheckInterval', 30.0),
            heartbeatInterval: $this->float($pool, 'heartbeatInterval', 0.0),
            validateOnBorrowAfterIdle: $this->float($pool, 'validateOnBorrowAfterIdle', 5.0),
            validateOnReturn: is_bool($pool['validateOnReturn'] ?? null) ? $pool['validateOnReturn'] : true,
            maxLifetime: $this->float($pool, 'maxLifetime', 1800.0),
            warnAfter: $this->float($pool, 'warnAfter', 0.25),
        );
    }

    /**
     * A size by its shorthand or its full key, or null when the block names neither as an integer.
     *
     * @param array<string, mixed> $pool The sizing block
     * @param string $short The shorthand key (min, max)
     * @param string $full The full key (minConnections, maxConnections)
     *
     * @return int|null
     */
    private function int(array $pool, string $short, string $full): int|null
    {
        $value = $pool[$short] ?? $pool[$full] ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * A sizing key as a float, or the PoolConfig default when absent or not
     * numeric.
     *
     * @param array<string, mixed> $pool The sizing block
     * @param string $key The key to read
     * @param float $default The default when absent
     *
     * @return float
     */
    private function float(array $pool, string $key, float $default): float
    {
        $value = $pool[$key] ?? null;

        return is_int($value) || is_float($value) ? (float) $value : $default;
    }

    /**
     * Narrow a sizing block's values to the string-keyed map poolConfig reads.
     *
     * @param array<mixed> $pool The sizing block as read from config
     *
     * @return array<string, mixed>
     */
    private function stringKeys(array $pool): array
    {
        $keys = [];

        foreach ($pool as $key => $value) {
            if (is_string($key)) {
                $keys[$key] = $value;
            }
        }

        return $keys;
    }
}
