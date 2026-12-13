<?php

declare(strict_types=1);

/**
 * PoolDrain is a server listener that drains every pool when a worker starts exiting.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Pool\Tests\Unit\Bridge;

use PHPdot\Config\Configuration;
use PHPdot\Pool\Bridge\PoolDrain;
use PHPdot\Pool\Pool;
use PHPdot\Pool\PoolRegistry;
use PHPdot\Pool\Tests\Fixtures\MapContainer;
use PHPdot\Pool\Tests\Fixtures\RegistryConnector;
use PHPdot\Server\Attribute\ServerListener;
use PHPdot\Server\Event\WorkerExiting;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;

final class PoolDrainTest extends TestCase
{
    private string $configDir;

    protected function setUp(): void
    {
        $this->configDir = sys_get_temp_dir() . '/phpdot-pool-drain-' . bin2hex(random_bytes(4));
        mkdir($this->configDir, 0o755, true);

        foreach (['database', 'redis'] as $name) {
            file_put_contents(
                "{$this->configDir}/{$name}.php",
                "<?php\n\ndeclare(strict_types=1);\n\nreturn ['host' => '{$name}.example', 'pool' => ['max' => 2]];\n",
            );
        }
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
    public function everyPoolIsDrainedWhenTheWorkerStartsExiting(): void
    {
        $registry = new PoolRegistry(new Configuration($this->configDir, 'production'), new MapContainer());
        $pools = [$registry->pool('database', RegistryConnector::class), $registry->pool('redis', RegistryConnector::class)];

        self::assertSame([false, false], array_map($this->draining(...), $pools));

        new PoolDrain($registry)(new ReflectionClass(WorkerExiting::class)->newInstanceWithoutConstructor());

        self::assertSame([true, true], array_map($this->draining(...), $pools));
        self::assertSame([false, false], array_map(static fn(Pool $pool): bool => $pool->isClosed(), $pools));
    }

    #[Test]
    public function aPoolFirstBuiltAfterTheDrainStartsDrained(): void
    {
        $registry = new PoolRegistry(new Configuration($this->configDir, 'production'), new MapContainer());

        new PoolDrain($registry)(new ReflectionClass(WorkerExiting::class)->newInstanceWithoutConstructor());

        self::assertTrue($this->draining($registry->pool('database', RegistryConnector::class)));
    }

    #[Test]
    public function theServerFindsItAsAListenerOfTheWorkerExitingEvent(): void
    {
        $class = new ReflectionClass(PoolDrain::class);
        $event = $class->getMethod('__invoke')->getParameters()[0]->getType();

        self::assertCount(1, $class->getAttributes(ServerListener::class));
        self::assertInstanceOf(ReflectionNamedType::class, $event);
        self::assertSame(WorkerExiting::class, $event->getName());
    }

    private function draining(Pool $pool): bool
    {
        return (bool) new ReflectionProperty(Pool::class, 'draining')->getValue($pool);
    }
}
