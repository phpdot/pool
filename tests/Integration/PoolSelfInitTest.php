<?php

declare(strict_types=1);

namespace PHPdot\Pool\Tests\Integration;

use PHPdot\Pool\Pool;
use PHPdot\Pool\PoolConfig;
use PHPdot\Pool\Tests\Fixtures\FakeConnector;
use PHPdot\Pool\Tests\Fixtures\SlowConnector;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;
use Swoole\Timer;

final class PoolSelfInitTest extends TestCase
{
    #[Test]
    public function theFirstBorrowInitialisesThePoolAndInitIsIdempotent(): void
    {
        \Co\run(function (): void {
            $connector = new FakeConnector();
            $pool = new Pool($connector, new PoolConfig(
                minConnections: 3,
                maxConnections: 5,
                idleCheckInterval: 1.0,
                maxIdleTime: 2.0,
            ));

            $connection = $pool->borrow();

            self::assertSame(3, $connector->createCount, 'minimum connections are created on the first borrow');
            self::assertSame(3, $pool->stats()->total);
            self::assertGreaterThanOrEqual(1, self::timerCount(), 'the maintenance timers start with the borrow');

            $pool->release($connection);
            $pool->init();

            self::assertSame(3, $connector->createCount, 'a second init is a no-op');
            self::assertSame(1, self::timerCount(), 'the idle timer is armed exactly once');

            $pool->close();
        });
    }

    #[Test]
    public function borrowersArrivingWhileThePoolInitialisesNeverPushItPastItsMaximum(): void
    {
        \Co\run(function (): void {
            $connector = new SlowConnector();
            $pool = new Pool($connector, new PoolConfig(minConnections: 3, maxConnections: 5, borrowTimeout: 2.0));
            $done = new WaitGroup();

            for ($i = 0; $i < 8; $i++) {
                $done->add();
                Coroutine::create(static function () use ($pool, $done): void {
                    $connection = $pool->borrow();
                    Coroutine::sleep(0.05);
                    $pool->release($connection);
                    $done->done();
                });
            }

            $done->wait();

            self::assertSame(5, $connector->createCount, 'the connections init opens count against the maximum from before they connect');
            self::assertSame(5, $pool->stats()->total);

            $pool->close();
        });
    }

    #[Test]
    public function aDrainArrivingWhileThePoolInitialisesLeavesNoTimerStartedBehindIt(): void
    {
        $left = -1;

        \Co\run(function () use (&$left): void {
            $pool = new Pool(new SlowConnector(), new PoolConfig(minConnections: 3, maxConnections: 5, idleCheckInterval: 1.0));

            Coroutine::create(static function () use ($pool): void {
                $pool->init();
            });

            $pool->drain();
            Coroutine::sleep(0.1);
            $left = self::timerCount();
            $pool->close();
        });

        self::assertSame(0, $left, 'an exiting worker is not held open by timers the drain had already stopped');
    }

    private static function timerCount(): int
    {
        return iterator_count(Timer::list());
    }
}
