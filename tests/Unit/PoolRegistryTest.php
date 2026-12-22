<?php

declare(strict_types=1);

namespace PHPdot\Pool\Tests\Unit;

use PHPdot\Config\Configuration;
use PHPdot\Container\Scope;
use PHPdot\Pool\ConnectorFactory;
use PHPdot\Pool\Exception\PoolException;
use PHPdot\Pool\PoolConfig;

use function PHPdot\Pool\pooled;

use PHPdot\Pool\PoolRegistry;
use PHPdot\Pool\Tests\Fixtures\FakeConnection;
use PHPdot\Pool\Tests\Fixtures\MapContainer;
use PHPdot\Pool\Tests\Fixtures\RegistryConfig;
use PHPdot\Pool\Tests\Fixtures\RegistryConnector;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionProperty;

final class PoolRegistryTest extends TestCase
{
    private string $configDir;

    protected function setUp(): void
    {
        $this->configDir = sys_get_temp_dir() . '/phpdot-pool-registry-' . bin2hex(random_bytes(4));
        mkdir($this->configDir, 0o755, true);
    }

    protected function tearDown(): void
    {
        $files = glob($this->configDir . '/*.php');

        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }

        rmdir($this->configDir);
    }

    #[Test]
    public function aDedicatedConnectionOutsideACoroutineIsClosedOnRelease(): void
    {
        $this->write('database.php', ['host' => 'db.example', 'pool' => ['max' => 4]]);
        $registry = $this->registry();

        $connection = $registry->connection('database', RegistryConnector::class);

        self::assertInstanceOf(FakeConnection::class, $connection);
        self::assertFalse($connection->closed, 'a dedicated connection is handed out live');

        $registry->release('database', RegistryConnector::class, $connection);

        self::assertTrue($connection->closed, 'a dedicated connection closes on release — never pooled');
    }

    #[Test]
    public function theConnectorHydratesItsConfigFromTheBlockAndSizesThePool(): void
    {
        $this->write('database.php', ['host' => 'db.example', 'port' => 4000, 'pool' => ['min' => 1, 'max' => 7]]);
        $registry = $this->registry();

        $registry->connection('database', RegistryConnector::class);

        $pool = $registry->pool('database', RegistryConnector::class);
        $config = new ReflectionProperty($pool, 'config');

        $poolConfig = $config->getValue($pool);
        self::assertInstanceOf(PoolConfig::class, $poolConfig);
        self::assertSame(7, $poolConfig->maxConnections, "the block's pool key sizes the pool");

        $connector = new ReflectionProperty($pool, 'connector');
        $registryConnector = $connector->getValue($pool);
        self::assertInstanceOf(RegistryConnector::class, $registryConnector);
        $built = $registryConnector->built;

        self::assertCount(1, $built);
        self::assertSame('db.example', $built[0]->host, "the block's remaining keys hydrate the connector's config");
        self::assertSame(4000, $built[0]->port);
    }

    #[Test]
    public function aDottedNameReadsItsPoolsSubBlock(): void
    {
        $this->write('redis.php', [
            'pools' => [
                'cache' => ['host' => 'cache.example', 'pool' => ['max' => 20]],
                'session' => ['host' => 'session.example'],
            ],
        ]);
        $registry = $this->registry();

        $connection = $registry->connection('redis.cache', RegistryConnector::class);
        $pool = $registry->pool('redis.cache', RegistryConnector::class);

        $connector = new ReflectionProperty($pool, 'connector');

        self::assertInstanceOf(FakeConnection::class, $connection);
        $registryConnector = $connector->getValue($pool);
        self::assertInstanceOf(RegistryConnector::class, $registryConnector);
        self::assertSame('cache.example', $registryConnector->built[0]->host, 'the sub-block hydrates, not the section');
    }

    #[Test]
    public function aMissingSectionOrSubBlockThrows(): void
    {
        $registry = $this->registry();

        $this->expectException(PoolException::class);
        $this->expectExceptionMessage('database');

        $registry->connection('database', RegistryConnector::class);
    }

    #[Test]
    public function pooledBuildsAScopedDefinitionOverBorrowAndRelease(): void
    {
        $this->write('database.php', ['host' => 'db.example']);
        $registry = $this->registry();
        $container = new MapContainer([PoolRegistry::class => $registry]);

        $definition = pooled('database', RegistryConnector::class);

        self::assertSame(Scope::SCOPED, $definition->scope, 'per-coroutine resolution, released at context end');

        self::assertNotNull($definition->factory);
        $connection = ($definition->factory)($container);
        self::assertInstanceOf(FakeConnection::class, $connection);
        self::assertFalse($connection->closed);

        self::assertNotNull($definition->onDestroy);
        ($definition->onDestroy)($connection, $container);
        self::assertTrue($connection->closed, 'the destroy hook releases through the registry');
    }

    #[Test]
    public function aFactoryBuildsTheConnectorFromItsOwnBlockAndThePoolKeySizesThePool(): void
    {
        $container = new MapContainer();
        $registry = new PoolRegistry(new Configuration($this->configDir, 'production'), $container);
        $given = [];
        $from = null;
        $factory = new ConnectorFactory(
            ['host' => 'reports.example', 'port' => 5433, 'pool' => ['min' => 1, 'max' => 3]],
            static function (array $block, ContainerInterface $container) use (&$given, &$from): RegistryConnector {
                $given = $block;
                $from = $container;
                $host = $block['host'] ?? null;
                $port = $block['port'] ?? null;

                return new RegistryConnector(new RegistryConfig(is_string($host) ? $host : '', is_int($port) ? $port : 0));
            },
        );

        $connection = $registry->connection('database.reports', $factory);
        $pool = $registry->pool('database.reports', $factory);

        self::assertInstanceOf(FakeConnection::class, $connection);
        self::assertSame(['host' => 'reports.example', 'port' => 5433], $given, 'the closure gets the block without its pool key');
        self::assertSame($container, $from, 'and the container, for what the connector needs beside its block');

        $poolConfig = new ReflectionProperty($pool, 'config')->getValue($pool);
        self::assertInstanceOf(PoolConfig::class, $poolConfig);
        self::assertSame(3, $poolConfig->maxConnections, "the factory block's pool key sizes the pool");

        $registry->release('database.reports', $factory, $connection);
        self::assertTrue($connection->closed, 'outside a coroutine the dedicated connection closes on release');
    }

    #[Test]
    public function pooledTakesAFactoryAndBorrowsAndReleasesThroughIt(): void
    {
        $registry = $this->registry();
        $container = new MapContainer([PoolRegistry::class => $registry]);
        $factory = new ConnectorFactory(['host' => 'reports.example'], static fn(array $block): RegistryConnector => new RegistryConnector(new RegistryConfig()));

        $definition = pooled('database.reports', $factory);

        self::assertSame(Scope::SCOPED, $definition->scope);
        self::assertNotNull($definition->factory);
        $connection = ($definition->factory)($container);
        self::assertInstanceOf(FakeConnection::class, $connection);

        self::assertNotNull($definition->onDestroy);
        ($definition->onDestroy)($connection, $container);
        self::assertTrue($connection->closed, 'the destroy hook releases through the registry');
    }

    #[Test]
    public function configPoolGivesTheDefaultsAndAPoolsOwnKeyOverridesThem(): void
    {
        $this->write('pool.php', ['maxConnections' => 12, 'maxLifetime' => 900, 'validateOnReturn' => false, 'heartbeatInterval' => 120]);
        $this->write('database.php', ['host' => 'db.example', 'pool' => ['max' => 4, 'maxLifetime' => 60]]);
        $this->write('redis.php', ['host' => 'r.example']);
        $registry = $this->registry();

        $database = $this->poolConfig($registry, 'database');
        $redis = $this->poolConfig($registry, 'redis');

        self::assertSame(4, $database->maxConnections, "the pool's own key wins");
        self::assertSame(60.0, $database->maxLifetime);
        self::assertFalse($database->validateOnReturn, 'the rest comes from config/pool.php');
        self::assertSame(120.0, $database->heartbeatInterval);
        self::assertSame(2, $database->minConnections);
        self::assertSame(12, $redis->maxConnections);
        self::assertSame(900.0, $redis->maxLifetime);
    }

    #[Test]
    public function aPoolsOwnCapLowersTheDefaultMinimum(): void
    {
        $this->write('pool.php', ['minConnections' => 5]);
        $this->write('database.php', ['host' => 'db.example', 'pool' => ['max' => 3]]);

        $database = $this->poolConfig($this->registry(), 'database');

        self::assertSame(3, $database->maxConnections);
        self::assertSame(3, $database->minConnections);
    }

    #[Test]
    public function withNoConfigPoolTheLifetimeIsHalfAnHour(): void
    {
        $this->write('database.php', ['host' => 'db.example']);

        self::assertSame(1800.0, $this->poolConfig($this->registry(), 'database')->maxLifetime);
    }

    private function poolConfig(PoolRegistry $registry, string $name): PoolConfig
    {
        $registry->connection($name, RegistryConnector::class);
        $pool = $registry->pool($name, RegistryConnector::class);
        $config = new ReflectionProperty($pool, 'config')->getValue($pool);
        self::assertInstanceOf(PoolConfig::class, $config);

        return $config;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function write(string $file, array $data): void
    {
        file_put_contents(
            $this->configDir . '/' . $file,
            "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($data, true) . ";\n",
        );
    }

    private function registry(): PoolRegistry
    {
        return new PoolRegistry(new Configuration($this->configDir, 'production'), new MapContainer());
    }
}
