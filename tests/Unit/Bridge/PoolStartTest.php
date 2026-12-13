<?php

declare(strict_types=1);

namespace PHPdot\Pool\Tests\Unit\Bridge;

use PHPdot\Config\Configuration;
use PHPdot\Pool\Bridge\PoolStart;
use PHPdot\Pool\PoolRegistry;
use PHPdot\Pool\Tests\Fixtures\MapContainer;
use PHPdot\Server\Attribute\ServerListener;
use PHPdot\Server\Event\WorkerStarted;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionNamedType;

final class PoolStartTest extends TestCase
{
    #[Test]
    public function theWorkersRegistryIsBuiltAsTheWorkerStarts(): void
    {
        $configDir = sys_get_temp_dir() . '/phpdot-pool-start-' . bin2hex(random_bytes(4));
        mkdir($configDir, 0o755, true);
        $registry = new PoolRegistry(new Configuration($configDir, 'production'), new MapContainer());
        rmdir($configDir);
        $container = new class ($registry) implements ContainerInterface {
            /**
             * @var list<string>
             */
            public array $asked = [];

            public function __construct(private readonly PoolRegistry $registry) {}

            public function get(string $id): object
            {
                $this->asked[] = $id;

                return $this->registry;
            }

            public function has(string $id): bool
            {
                return $id === PoolRegistry::class;
            }
        };

        new PoolStart($container)(new ReflectionClass(WorkerStarted::class)->newInstanceWithoutConstructor());

        self::assertSame([PoolRegistry::class], $container->asked);
    }

    #[Test]
    public function theServerFindsItAsAListenerOfTheWorkerStartedEvent(): void
    {
        $class = new ReflectionClass(PoolStart::class);
        $event = $class->getMethod('__invoke')->getParameters()[0]->getType();

        self::assertCount(1, $class->getAttributes(ServerListener::class));
        self::assertInstanceOf(ReflectionNamedType::class, $event);
        self::assertSame(WorkerStarted::class, $event->getName());
    }
}
