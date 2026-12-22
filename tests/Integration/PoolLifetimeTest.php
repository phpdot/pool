<?php

declare(strict_types=1);

namespace PHPdot\Pool\Tests\Integration;

use PHPdot\Pool\Pool;
use PHPdot\Pool\PoolConfig;
use PHPdot\Pool\Tests\Fixtures\FakeConnector;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

/**
 * A connection older than maxLifetime is closed instead of reused, on release and by the idle check, never while it
 * is borrowed, and replaced so the pool keeps its minimum.
 */
final class PoolLifetimeTest extends TestCase
{
    #[Test]
    public function a_connection_past_its_lifetime_is_closed_on_release_and_replaced(): void
    {
        \Co\run(function (): void {
            $connector = new FakeConnector();
            $pool = new Pool($connector, self::config(maxLifetime: 0.1, idleCheckInterval: 0.0));
            $pool->init();

            $first = $pool->borrow();
            Coroutine::sleep(0.15);
            $pool->release($first);

            self::assertSame(1, $connector->closeCount, 'retired on release');
            self::assertSame(1, $pool->stats()->total, 'replaced to keep the minimum');
            self::assertNotSame($first, $pool->borrow());

            $pool->close();
        });
    }

    #[Test]
    public function a_young_connection_goes_back_to_the_pool(): void
    {
        \Co\run(function (): void {
            $connector = new FakeConnector();
            $pool = new Pool($connector, self::config(maxLifetime: 60.0, idleCheckInterval: 0.0));
            $pool->init();

            $first = $pool->borrow();
            $pool->release($first);

            self::assertSame(0, $connector->closeCount);
            self::assertSame($first, $pool->borrow());

            $pool->close();
        });
    }

    #[Test]
    public function a_borrowed_connection_is_never_retired_while_it_is_out(): void
    {
        \Co\run(function (): void {
            $connector = new FakeConnector();
            $pool = new Pool($connector, self::config(maxLifetime: 0.1, idleCheckInterval: 0.05));
            $pool->init();

            $held = $pool->borrow();
            Coroutine::sleep(0.3);

            self::assertSame(0, $connector->closeCount, 'the idle check leaves a borrowed connection alone');

            $pool->release($held);

            self::assertSame(1, $connector->closeCount);

            $pool->close();
        });
    }

    #[Test]
    public function the_idle_check_retires_an_old_idle_connection_even_at_the_minimum(): void
    {
        \Co\run(function (): void {
            $connector = new FakeConnector();
            $pool = new Pool($connector, self::config(maxLifetime: 0.1, idleCheckInterval: 0.05));
            $pool->init();

            Coroutine::sleep(0.3);

            self::assertGreaterThanOrEqual(1, $connector->closeCount, 'retired while idle');
            self::assertSame(1, $pool->stats()->total, 'refilled to the minimum');

            $pool->close();
        });
    }

    #[Test]
    public function zero_never_retires(): void
    {
        \Co\run(function (): void {
            $connector = new FakeConnector();
            $pool = new Pool($connector, self::config(maxLifetime: 0.0, idleCheckInterval: 0.05));
            $pool->init();

            $first = $pool->borrow();
            Coroutine::sleep(0.2);
            $pool->release($first);
            Coroutine::sleep(0.1);

            self::assertSame(0, $connector->closeCount);
            self::assertSame($first, $pool->borrow());

            $pool->close();
        });
    }

    #[Test]
    public function connections_retired_together_never_take_the_pool_past_its_maximum(): void
    {
        $peak = 0;

        \Co\run(function () use (&$peak): void {
            $connector = new FakeConnector();
            $pool = new Pool($connector, new PoolConfig(
                minConnections: 2,
                maxConnections: 2,
                maxIdleTime: 0.0,
                idleCheckInterval: 0.0,
                heartbeatInterval: 0.0,
                validateOnBorrowAfterIdle: -1.0,
                validateOnReturn: false,
                maxLifetime: 0.1,
            ));
            $pool->init();

            $first = $pool->borrow();
            $second = $pool->borrow();
            Coroutine::sleep(0.15);
            $connector->connectDelay = 0.05;

            $done = new Channel(3);
            Coroutine::create(static function () use ($pool, $first, $done): void {
                $pool->release($first);
                $done->push(true);
            });
            Coroutine::create(static function () use ($pool, $second, $done): void {
                $pool->release($second);
                $done->push(true);
            });
            Coroutine::create(static function () use ($pool, $done, &$peak): void {
                for ($i = 0; $i < 10; $i++) {
                    $peak = max($peak, $pool->stats()->total);
                    Coroutine::sleep(0.02);
                }
                $done->push(true);
            });

            for ($i = 0; $i < 3; $i++) {
                $done->pop();
            }

            $peak = max($peak, $pool->stats()->total);
            $pool->close();
        });

        self::assertLessThanOrEqual(2, $peak);
    }

    private static function config(float $maxLifetime, float $idleCheckInterval): PoolConfig
    {
        return new PoolConfig(
            minConnections: 1,
            maxConnections: 2,
            maxIdleTime: 0.0,
            idleCheckInterval: $idleCheckInterval,
            heartbeatInterval: 0.0,
            validateOnBorrowAfterIdle: -1.0,
            validateOnReturn: false,
            maxLifetime: $maxLifetime,
        );
    }
}
