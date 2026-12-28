<?php

declare(strict_types=1);

/**
 * Generic coroutine-safe connection pool built on Swoole\Coroutine\Channel.
 *
 * Holds objects of any type. Manages creation, borrowing, releasing,
 * idle cleanup, optional heartbeat, and shutdown.
 *
 * Created in onWorkerStart, closed in onWorkerStop.
 * Coroutine safety provided by Channel at the C level.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Pool;

use Closure;
use PHPdot\Contracts\Pool\ConnectorInterface;
use PHPdot\Pool\Exception\BorrowTimeoutException;
use PHPdot\Pool\Exception\PoolClosedException;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Timer;
use Throwable;

final class Pool
{
    /**
     * @var Channel<PooledItem>
     */
    private Channel $channel;

    private int $currentCount = 0;

    /**
     * @var array<int, float> spl_object_id => when it was created, for borrowed connections
     */
    private array $borrowed = [];

    /**
     * @var array<int, int> spl_object_id => its entry in the holdings, for every connection that is not idle
     */
    private array $entries = [];

    private bool $closed = false;

    /**
     * Set at worker exit: timers stop AND the release path closes instead of
     * validating. A liveness ping on release is a SOCKET READ, and a read
     * parked on a silent socket outlives every configured timeout under the
     * coroutine hooks — the parked release then holds the worker drain for
     * its full window. Closing answers instantly, and a borrower that still
     * needs a connection during the drain gets a fresh one.
     */
    private bool $draining = false;

    private bool $initialized = false;

    private null|int $idleTimerId = null;

    private null|int $heartbeatTimerId = null;

    private int $borrowCount = 0;

    private int $releaseCount = 0;

    private int $discardCount = 0;

    private int $createCount = 0;

    private int $closeCount = 0;

    private int $timeoutCount = 0;

    private readonly WaitWatch $watch;

    /**
     * Create a pool bound to a connector and its configuration.
     *
     * @param ConnectorInterface $connector
     * @param PoolConfig $config
     * @param string $name What a wait that runs out calls this pool
     * @param Holdings $holdings Shared by the pools of one worker, so that wait also says what its holders have in the others
     * @param (Closure(LongWait): mixed)|null $tell Hears of waits longer than `warnAfter`, once a second at most
     */
    public function __construct(
        private readonly ConnectorInterface $connector,
        private readonly PoolConfig $config = new PoolConfig(),
        private readonly string $name = '',
        private readonly Holdings $holdings = new Holdings(),
        Closure|null $tell = null,
    ) {
        $this->channel = new Channel($config->maxConnections);
        $this->watch = new WaitWatch($config->warnAfter, $this->picture(...), $tell);
    }

    /**
     * Initialize the pool: create minConnections and start timers.
     *
     * Idempotent — a second call is a no-op, so the explicit call and the
     * first-borrow self-initialisation can never double-arm the timers.
     *
     * MUST be called inside a Swoole coroutine context.
     *
     * @return void
     */
    public function init(): void
    {
        if ($this->initialized) {
            return;
        }

        $this->initialized = true;

        $now = microtime(true);

        for ($i = 0; $i < $this->config->minConnections && $this->currentCount < $this->config->maxConnections; $i++) {
            /**
             * The slot is taken before connect() yields, as borrow() does, so a borrower arriving meanwhile cannot
             * take it too and push the pool past maxConnections.
             */
            $this->currentCount++;
            $entry = $this->holdings->begin($this->name, Holdings::OPENS);

            try {
                $connection = $this->connector->connect();
                $this->channel->push(new PooledItem($connection, $now, $now));
                $this->createCount++;
            } catch (Throwable) {
                $this->currentCount--;
            } finally {
                $this->holdings->end($entry);
            }
        }

        /**
         * connect() yields: a drain or close that arrived meanwhile must not find its timers started again behind it,
         * holding the exiting worker open.
         */
        if (!$this->draining && !$this->closed) {
            $this->startTimers();
        }
    }

    /**
     * Borrow a connection from the pool.
     *
     * The first borrow initialises the pool: minimum connections are created
     * and the maintenance timers start, inside the coroutine the borrow runs
     * in — so a pool that is merely constructed and used is never a pool
     * whose sizing and idle configuration silently do nothing.
     *
     * When the pool grows on demand, the slot is reserved (`currentCount++`) before
     * the yielding `connect()` call, so concurrent coroutines cannot both pass the
     * `< maxConnections` check and overshoot the cap; the slot is released on failure.
     *
     * @throws BorrowTimeoutException If no connection available within borrowTimeout
     * @throws PoolClosedException If the pool has been closed
     *
     * @return object
     */
    public function borrow(): object
    {
        if ($this->closed) {
            throw new PoolClosedException('Connection pool is closed');
        }

        if (!$this->initialized) {
            $this->init();
        }

        $wait = null;

        try {
            return $this->taken($wait);
        } finally {
            if ($wait !== null) {
                $this->watch->end($wait);
            }
        }
    }

    /**
     * @param int|null $wait The watch's name of the wait, set when this has to wait at all
     *
     * @throws BorrowTimeoutException If no connection available within borrowTimeout
     */
    private function taken(int|null &$wait): object
    {
        $began = microtime(true);
        $deadline = $began + $this->config->borrowTimeout;

        while (true) {
            $item = $this->channel->pop(0.001);

            if ($item instanceof PooledItem) {
                $entry = $this->holdings->begin($this->name, Holdings::CHECKS);
                $live = $this->validateBorrowedItem($item);

                if ($live !== null) {
                    return $this->markBorrowed($live, $item->createdAt, $entry);
                }

                $this->holdings->end($entry);

                continue;
            }

            if ($this->currentCount < $this->config->maxConnections) {
                $this->currentCount++;
                $entry = $this->holdings->begin($this->name, Holdings::OPENS);

                try {
                    $connection = $this->connector->connect();
                    $this->createCount++;

                    return $this->markBorrowed($connection, microtime(true), $entry);
                } catch (Throwable $e) {
                    $this->currentCount--;
                    $this->holdings->end($entry);

                    throw $e;
                }
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0) {
                break;
            }

            $wait ??= $this->watch->begin($began);
            $item = $this->waited($remaining);

            if ($item instanceof PooledItem) {
                $entry = $this->holdings->begin($this->name, Holdings::CHECKS);
                $live = $this->validateBorrowedItem($item);

                if ($live !== null) {
                    return $this->markBorrowed($live, $item->createdAt, $entry);
                }

                $this->holdings->end($entry);

                continue;
            }

            break;
        }

        $this->timeoutCount++;

        $entry = $this->holdings->begin($this->name, Holdings::WAITS, $deadline - $this->config->borrowTimeout);

        try {
            $picture = $this->holdings->picture($this->name);

            throw BorrowTimeoutException::after(
                $this->config->borrowTimeout,
                $this->name,
                $this->currentCount,
                $this->config->maxConnections,
                $this->getWaitingCount(),
                $picture['holders'],
                $picture['waiters'],
            );
        } finally {
            $this->holdings->end($entry);
        }
    }

    /**
     * Wait for a connection to come back, noted for as long as it lasts, so that another wait that runs out sees it.
     *
     * @return mixed What the channel gave
     */
    private function waited(float $seconds): mixed
    {
        $entry = $this->holdings->begin($this->name, Holdings::WAITS, microtime(true) - $this->config->borrowTimeout + $seconds);

        try {
            return $this->channel->pop($seconds);
        } finally {
            $this->holdings->end($entry);
        }
    }

    /**
     * What stands in the pool now, for one that has waited too long.
     */
    private function picture(float $waited): LongWait
    {
        return new LongWait(
            pool: $this->name,
            at: microtime(true),
            waited: $waited,
            crossed: 1,
            waiting: $this->getWaitingCount(),
            total: $this->currentCount,
            max: $this->config->maxConnections,
            holders: $this->holdings->of($this->name),
            waiters: $this->holdings->waitingWhileHolding($this->name),
        );
    }

    /**
     * Validate a popped item per the validate-on-borrow policy.
     *
     * Returns the connection if it should be handed out, or null if it was
     * past its lifetime or dead and has been closed (caller should try again).
     *
     * @param PooledItem $item
     *
     * @return ?object
     */
    private function validateBorrowedItem(PooledItem $item): object|null
    {
        if ($this->retired($item->createdAt)) {
            $this->closeConnection($item->connection);

            return null;
        }

        if ($this->draining || !$this->shouldValidateOnBorrow($item)) {
            return $item->connection;
        }

        if ($this->connector->isAlive($item->connection)) {
            return $item->connection;
        }

        $this->closeConnection($item->connection);

        return null;
    }

    /**
     * Decide whether the popped item needs an `isAlive()` check before being
     * handed to the caller. Honours `validateOnBorrowAfterIdle`:
     * positive = TTL gate (validate when idle ≥ value), 0.0 = always validate,
     * negative = disabled.
     *
     * @param PooledItem $item
     *
     * @return bool
     */
    private function shouldValidateOnBorrow(PooledItem $item): bool
    {
        $threshold = $this->config->validateOnBorrowAfterIdle;

        if ($threshold < 0.0) {
            return false;
        }

        return microtime(true) - $item->lastReleasedAt >= $threshold;
    }

    /**
     * Return a connection to the pool for reuse.
     *
     * Every returned connection is cleaned through the connector's `reset()`
     * first; one that cannot be cleaned is closed and the pool refilled. Only
     * then, when `validateOnReturn` is set, is it checked with `isAlive()`.
     * Double release is silently ignored to prevent Channel corruption.
     *
     * @param object $connection
     *
     * @return void
     */
    public function release(object $connection): void
    {
        $id = spl_object_id($connection);

        if (!isset($this->borrowed[$id])) {
            return;
        }

        $createdAt = $this->borrowed[$id];
        $entry = $this->entries[$id];
        unset($this->borrowed[$id], $this->entries[$id]);
        $this->releaseCount++;
        $this->holdings->become($entry, Holdings::CLEANS);

        try {
            $this->takeBack($connection, $createdAt);
        } finally {
            $this->holdings->end($entry);
        }
    }

    /**
     * Put a returned connection among the idle ones, or close it when it is no longer fit for that.
     */
    private function takeBack(object $connection, float $createdAt): void
    {

        if ($this->closed || $this->draining) {
            $this->closeConnection($connection);

            return;
        }

        if ($this->retired($createdAt)) {
            $this->closeConnection($connection);
            $this->refill();

            return;
        }

        /**
         * Cleaned always, whatever validateOnReturn says: that setting governs the liveness check, and a pool that
         * skips the check must still never hand one borrower's transaction or session settings to the next.
         */
        if (!$this->cleaned($connection)) {
            $this->closeConnection($connection);
            $this->refill();

            return;
        }

        if ($this->config->validateOnReturn && !$this->checked($connection)) {
            $this->closeConnection($connection);
            $this->refill();

            return;
        }

        $this->channel->push(new PooledItem($connection, microtime(true), $createdAt));
    }

    /**
     * Check a cleaned connection with the connector's isAlive(), and say whether the pool can still take it back.
     *
     * The ping talks to the server and yields, as reset() does: a close or drain that arrived meanwhile must not find
     * the connection pushed into a channel nobody takes from again, so the pool's state is asked after it.
     *
     * @param object $connection
     *
     * @return bool
     */
    private function checked(object $connection): bool
    {
        return $this->connector->isAlive($connection) && !$this->closed && !$this->draining;
    }

    /**
     * Clean a returned connection through its connector, and say whether the pool can still take it back. A connector
     * that throws despite its contract counts as a connection that could not be cleaned.
     *
     * reset() talks to the server and yields: a close or drain that arrived meanwhile must not find the connection
     * pushed into a channel nobody takes from again, so the pool's state is asked after it.
     *
     * @param object $connection
     *
     * @return bool
     */
    private function cleaned(object $connection): bool
    {
        try {
            $clean = $this->connector->reset($connection);
        } catch (Throwable) {
            $clean = false;
        }

        return $clean && !$this->closed && !$this->draining;
    }

    /**
     * Whether a connection created then has lived past maxLifetime and must be retired.
     *
     * @param float $createdAt
     *
     * @return bool
     */
    private function retired(float $createdAt): bool
    {
        return $this->config->maxLifetime > 0.0 && microtime(true) - $createdAt >= $this->config->maxLifetime;
    }

    /**
     * Discard a connection permanently. Not returned to pool.
     *
     * @param object $connection
     *
     * @return void
     */
    public function discard(object $connection): void
    {
        $id = spl_object_id($connection);

        if (!isset($this->borrowed[$id])) {
            return;
        }

        $this->holdings->end($this->entries[$id]);
        unset($this->borrowed[$id], $this->entries[$id]);
        $this->discardCount++;
        $this->closeConnection($connection);
    }

    /**
     * Get current pool statistics snapshot.
     *
     * @return PoolStats
     */
    public function stats(): PoolStats
    {
        return new PoolStats(
            active: count($this->borrowed),
            idle: $this->channel->length(),
            total: $this->currentCount,
            borrowCount: $this->borrowCount,
            releaseCount: $this->releaseCount,
            discardCount: $this->discardCount,
            createCount: $this->createCount,
            closeCount: $this->closeCount,
            timeoutCount: $this->timeoutCount,
            waitingCount: $this->getWaitingCount(),
        );
    }

    /**
     * The longest anybody waited for a connection since this was last asked, whoever still waits among them. One
     * reader only: asking begins the next stretch.
     */
    public function takeLongestWait(): float
    {
        return $this->watch->takeLongest();
    }

    /**
     * Shut down the pool. Stops timers and closes all idle connections.
     * Borrowed connections will be closed when released/discarded.
     *
     * Draining the channel needs a coroutine (`Channel::pop`); when close() runs
     * outside one (e.g. onWorkerStop during shutdown) the drain is skipped — closing
     * the channel releases the pooled items and their connections close on destruction.
     *
     * @return void
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->stopTimers();

        if (Coroutine::getCid() !== -1) {
            while (!$this->channel->isEmpty()) {
                $item = $this->channel->pop(0.001);

                if ($item instanceof PooledItem) {
                    $this->closeConnection($item->connection);
                }
            }
        }

        $this->channel->close();
    }

    /**
     * Suspend background maintenance for a graceful worker/process exit.
     *
     * Stops the idle-cleanup and heartbeat timers so the pool no longer keeps
     * the coroutine reactor alive, WITHOUT closing the pool: in-flight and
     * waiting borrow() calls still complete against live connections instead of
     * being kicked with a PoolClosedException or BorrowTimeoutException. Pooled
     * connections are closed by the OS when the worker process exits.
     *
     * Use this on Swoole's onWorkerExit (fires during the drain). Use close()
     * for a full synchronous shutdown that also drains and closes idle
     * connections.
     *
     * @return void
     */
    public function suspendTimers(): void
    {
        $this->stopTimers();
    }

    /**
     * The worker-exit call: stop the maintenance timers AND stop validating.
     *
     * Validation is a socket read, and under the coroutine hooks a read
     * parked on a silent socket outlives every timeout — one parked
     * release-ping measurably holds a worker drain for its full window.
     * Releasing closes instead; a borrower that still needs a connection
     * during the drain gets a fresh one.
     *
     * @return void
     */
    public function drain(): void
    {
        $this->draining = true;

        $this->stopTimers();
    }

    /**
     * Check if the pool has been closed.
     *
     * @return bool
     */
    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * Get the number of coroutines waiting for a connection.
     *
     * @return int
     */
    private function getWaitingCount(): int
    {
        $stats = $this->channel->stats();
        $consumerNum = $stats['consumer_num'] ?? 0;

        return is_int($consumerNum) ? $consumerNum : 0;
    }

    /**
     * Mark a connection as borrowed and increment the borrow counter.
     *
     * @param object $connection
     * @param int $entry The holdings entry it was opened or checked under, held from now on
     *
     * @return object
     */
    private function markBorrowed(object $connection, float $createdAt, int $entry): object
    {
        $this->borrowed[spl_object_id($connection)] = $createdAt;
        $this->entries[spl_object_id($connection)] = $entry;
        $this->holdings->become($entry, Holdings::HOLDS);
        $this->borrowCount++;

        return $connection;
    }

    /**
     * Close a connection and update counters.
     *
     * @param object $connection
     *
     * @return void
     */
    private function closeConnection(object $connection): void
    {
        try {
            $this->connector->close($connection);
        } catch (Throwable) {
        }

        $this->currentCount--;
        $this->closeCount++;
    }

    /**
     * Start idle cleanup and heartbeat timers.
     *
     * @return void
     */
    private function startTimers(): void
    {
        if ($this->config->idleCheckInterval > 0.0 && ($this->config->maxIdleTime > 0.0 || $this->config->maxLifetime > 0.0)) {
            $timerId = Timer::tick(
                (int) ($this->config->idleCheckInterval * 1000),
                $this->idleCleanup(...),
            );

            if ($timerId !== false) {
                $this->idleTimerId = $timerId;
            }
        }

        if ($this->config->heartbeatInterval > 0.0) {
            $timerId = Timer::tick(
                (int) ($this->config->heartbeatInterval * 1000),
                $this->heartbeat(...),
            );

            if ($timerId !== false) {
                $this->heartbeatTimerId = $timerId;
            }
        }
    }

    /**
     * Stop all timers.
     *
     * @return void
     */
    private function stopTimers(): void
    {
        $this->watch->stop();

        if ($this->idleTimerId !== null) {
            Timer::clear($this->idleTimerId);
            $this->idleTimerId = null;
        }

        if ($this->heartbeatTimerId !== null) {
            Timer::clear($this->heartbeatTimerId);
            $this->heartbeatTimerId = null;
        }
    }

    /**
     * Idle cleanup: close connections past maxLifetime, whatever minConnections
     * says, and connections idle too long while above minConnections; then
     * refill. Skips if borrowers are waiting.
     *
     * @return void
     */
    private function idleCleanup(): void
    {
        if ($this->closed) {
            return;
        }

        if ($this->getWaitingCount() > 0) {
            return;
        }

        $now = microtime(true);
        $keep = [];

        while (!$this->channel->isEmpty()) {
            $item = $this->channel->pop(0.001);

            if (!$item instanceof PooledItem) {
                break;
            }

            $idleSeconds = $now - $item->lastReleasedAt;

            if ($this->retired($item->createdAt)) {
                $this->closeConnection($item->connection);
            } elseif ($this->config->maxIdleTime > 0.0 && $idleSeconds > $this->config->maxIdleTime && $this->currentCount > $this->config->minConnections) {
                $this->closeConnection($item->connection);
            } else {
                $keep[] = $item;
            }
        }

        foreach ($keep as $item) {
            $this->channel->push($item);
        }

        $this->refill();
    }

    /**
     * Heartbeat: check idle connections are alive, replace dead ones.
     * Skips if borrowers are waiting.
     *
     * @return void
     */
    private function heartbeat(): void
    {
        if ($this->closed) {
            return;
        }

        if ($this->getWaitingCount() > 0) {
            return;
        }

        $keep = [];

        while (!$this->channel->isEmpty()) {
            $item = $this->channel->pop(0.001);

            if (!$item instanceof PooledItem) {
                break;
            }

            $entry = $this->holdings->begin($this->name, Holdings::CHECKS);

            try {
                if ($this->connector->isAlive($item->connection)) {
                    $keep[] = $item;
                } else {
                    $this->closeConnection($item->connection);
                }
            } finally {
                $this->holdings->end($entry);
            }
        }

        foreach ($keep as $item) {
            $this->channel->push($item);
        }

        $this->refill();
    }

    /**
     * Refill pool to minConnections if it has dropped below; never for a pool
     * that is closed or draining.
     *
     * @return void
     */
    private function refill(): void
    {
        if ($this->closed || $this->draining) {
            return;
        }

        while ($this->currentCount < $this->config->minConnections) {
            /**
             * The slot is reserved before connect(), which yields: two refills, or a refill and a growing borrow,
             * never pass maxConnections together.
             */
            $this->currentCount++;

            $entry = $this->holdings->begin($this->name, Holdings::OPENS);

            try {
                $connection = $this->connector->connect();
            } catch (Throwable) {
                $this->currentCount--;

                break;
            } finally {
                $this->holdings->end($entry);
            }

            $now = microtime(true);

            if ($this->stopping()) {
                $this->closeConnection($connection);

                return;
            }

            $this->channel->push(new PooledItem($connection, $now, $now));
            $this->createCount++;
        }
    }

    /**
     * Whether the pool closed or began draining, read again after a call that yields.
     */
    private function stopping(): bool
    {
        return $this->closed || $this->draining;
    }
}
