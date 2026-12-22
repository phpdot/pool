<?php

declare(strict_types=1);

namespace PHPdot\Pool\Tests\Integration;

use PHPdot\Pool\Pool;
use PHPdot\Pool\PoolConfig;
use PHPdot\Pool\Tests\Fixtures\FakeConnection;
use PHPdot\Pool\Tests\Fixtures\FakeConnector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

/**
 * Every connection the pool takes back is cleaned through the connector's reset(), whatever validateOnReturn says:
 * cleaning is not the liveness check.
 */
final class PoolResetTest extends TestCase
{
    /**
     * @return iterable<string, array{bool}>
     */
    public static function validation(): iterable
    {
        yield 'validateOnReturn on' => [true];
        yield 'validateOnReturn off' => [false];
    }

    #[Test]
    #[DataProvider('validation')]
    public function every_release_resets_the_connection_whatever_validate_on_return_says(bool $validateOnReturn): void
    {
        \Co\run(function () use ($validateOnReturn): void {
            $connector = new FakeConnector();
            $pool = new Pool($connector, self::config($validateOnReturn));

            for ($i = 0; $i < 3; $i++) {
                $pool->release($pool->borrow());
            }

            self::assertSame(3, $connector->resetCount);
            self::assertSame($validateOnReturn ? 3 : 0, $connector->isAliveCount);
            self::assertSame(1, $connector->createCount);

            $pool->close();
        });
    }

    #[Test]
    public function the_connection_is_reset_before_it_is_checked(): void
    {
        \Co\run(function (): void {
            $connector = new FakeConnector();
            $pool = new Pool($connector, self::config(true));

            $pool->release($pool->borrow());

            self::assertSame(['reset', 'isAlive'], $connector->calls);

            $pool->close();
        });
    }

    #[Test]
    #[DataProvider('validation')]
    public function a_connection_that_cannot_be_reset_is_closed_and_the_pool_refilled(bool $validateOnReturn): void
    {
        \Co\run(function () use ($validateOnReturn): void {
            $connector = new FakeConnector();
            $pool = new Pool($connector, self::config($validateOnReturn));
            $pool->init();

            $connection = $pool->borrow();
            self::assertInstanceOf(FakeConnection::class, $connection);
            $connector->resetResult = false;

            $pool->release($connection);

            self::assertTrue($connection->closed);
            self::assertSame(0, $connector->isAliveCount);
            self::assertSame(2, $connector->createCount);
            self::assertSame(1, $pool->stats()->idle);
            self::assertSame(1, $pool->stats()->total);
            self::assertNotSame($connection, $pool->borrow());

            $pool->close();
        });
    }

    #[Test]
    public function a_draining_pool_closes_a_returned_connection_without_resetting_it(): void
    {
        \Co\run(function (): void {
            $connector = new FakeConnector();
            $pool = new Pool($connector, self::config(false));

            $connection = $pool->borrow();
            self::assertInstanceOf(FakeConnection::class, $connection);
            $pool->drain();
            $pool->release($connection);

            self::assertSame(0, $connector->resetCount);
            self::assertTrue($connection->closed);
        });
    }

    #[Test]
    public function a_closed_pool_closes_a_returned_connection_without_resetting_it(): void
    {
        \Co\run(function (): void {
            $connector = new FakeConnector();
            $pool = new Pool($connector, self::config(false));

            $connection = $pool->borrow();
            self::assertInstanceOf(FakeConnection::class, $connection);
            $pool->close();
            $pool->release($connection);

            self::assertSame(0, $connector->resetCount);
            self::assertTrue($connection->closed);
        });
    }

    #[Test]
    public function a_pool_closed_while_the_reset_waits_closes_the_connection_instead_of_keeping_it(): void
    {
        \Co\run(function (): void {
            $connector = new FakeConnector();
            $connector->resetDelay = 0.05;
            $pool = new Pool($connector, self::config(false));

            $connection = $pool->borrow();
            self::assertInstanceOf(FakeConnection::class, $connection);

            Coroutine::create(static function () use ($pool): void {
                Coroutine::sleep(0.01);
                $pool->close();
            });

            $pool->release($connection);

            self::assertSame(1, $connector->resetCount);
            self::assertTrue($connection->closed);
            self::assertSame(0, $pool->stats()->total);
        });
    }

    #[Test]
    public function a_pool_closed_while_the_return_ping_waits_closes_the_connection_instead_of_keeping_it(): void
    {
        \Co\run(function (): void {
            $connector = new FakeConnector();
            $connector->aliveDelay = 0.05;
            $pool = new Pool($connector, self::config(true));

            $connection = $pool->borrow();
            self::assertInstanceOf(FakeConnection::class, $connection);

            Coroutine::create(static function () use ($pool): void {
                Coroutine::sleep(0.01);
                $pool->close();
            });

            $pool->release($connection);

            self::assertSame(1, $connector->isAliveCount);
            self::assertTrue($connection->closed);
            self::assertSame(0, $pool->stats()->total);
        });
    }

    #[Test]
    public function a_pool_draining_while_the_reset_waits_closes_the_connection_instead_of_keeping_it(): void
    {
        \Co\run(function (): void {
            $connector = new FakeConnector();
            $connector->resetDelay = 0.05;
            $pool = new Pool($connector, self::config(false));

            $connection = $pool->borrow();
            self::assertInstanceOf(FakeConnection::class, $connection);

            Coroutine::create(static function () use ($pool): void {
                Coroutine::sleep(0.01);
                $pool->drain();
            });

            $pool->release($connection);

            self::assertTrue($connection->closed);
            self::assertSame(0, $pool->stats()->idle);
            self::assertSame(0, $pool->stats()->total);
        });
    }

    private static function config(bool $validateOnReturn): PoolConfig
    {
        return new PoolConfig(
            minConnections: 1,
            maxConnections: 1,
            heartbeatInterval: 0.0,
            maxIdleTime: 0.0,
            validateOnBorrowAfterIdle: -1.0,
            validateOnReturn: $validateOnReturn,
        );
    }
}
