<?php

declare(strict_types=1);

namespace PHPdot\Pool\Tests\Unit\Bridge;

use Closure;
use PHPdot\Config\Configuration;
use PHPdot\Contracts\Server\WorkerNumbersInterface;
use PHPdot\Pool\Bridge\PoolStart;
use PHPdot\Pool\PoolRegistry;
use PHPdot\Pool\Tests\Fixtures\MapContainer;
use PHPdot\Server\Attribute\ServerListener;
use PHPdot\Server\Event\WorkerStarted;
use PHPdot\Server\Server;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;

final class PoolStartTest extends TestCase
{
    #[Test]
    public function theWorkersRegistryIsBuiltAsTheWorkerStartsAndGivesItsNumbers(): void
    {
        $numbers = new class implements WorkerNumbersInterface {
            /**
             * @var array<string, Closure(): array<string, mixed>>
             */
            public array $sources = [];

            public function source(string $name, Closure $numbers): void
            {
                $this->sources[$name] = $numbers;
            }

            public function handled(string $kind, string $what, float $seconds, bool $failed): void {}
        };

        $this->start(new MapContainer([PoolRegistry::class => $this->registry(), WorkerNumbersInterface::class => $numbers]));

        self::assertSame(['pools'], array_keys($numbers->sources));
        self::assertSame([], $numbers->sources['pools']());
    }

    #[Test]
    public function aServerThatGathersNoNumbersStartsThePoolsAllTheSame(): void
    {
        $this->expectNotToPerformAssertions();

        $this->start(new MapContainer([PoolRegistry::class => $this->registry()]));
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

    private function start(MapContainer $container): void
    {
        new PoolStart($container)(new WorkerStarted(new Server($container), 3));
    }

    private function registry(): PoolRegistry
    {
        $configDir = sys_get_temp_dir() . '/phpdot-pool-start-' . bin2hex(random_bytes(4));
        mkdir($configDir, 0o755, true);
        $registry = new PoolRegistry(new Configuration($configDir, 'production'), new MapContainer());
        rmdir($configDir);

        return $registry;
    }
}
