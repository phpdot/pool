<?php

declare(strict_types=1);

namespace PHPdot\Pool\Tests\Integration;

use PHPdot\Pool\Exception\BorrowTimeoutException;
use PHPdot\Pool\Holdings;
use PHPdot\Pool\Pool;
use PHPdot\Pool\PoolConfig;
use PHPdot\Pool\Tests\Fixtures\FakeConnector;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

final class PoolWaitToldTest extends TestCase
{
    /**
     * @var array<int, string>
     */
    private array $works = [];

    #[Test]
    public function twoPoolsThatWaitForEachOtherAreBothSeenInOneMessage(): void
    {
        $said = [];

        \Co\run(function () use (&$said): void {
            $holdings = $this->holdings();
            $redis = $this->pool('redis.default', $holdings, 0.1);
            $database = $this->pool('database.main', $holdings, 0.5);

            $this->work('POST /members', static function () use ($redis, $database, &$said): void {
                $held = $redis->borrow();
                Coroutine::sleep(0.02);
                self::ask($database, $said);
                $redis->release($held);
            });
            $this->work('socket live.as_of', static function () use ($redis, $database, &$said): void {
                $held = $database->borrow();
                Coroutine::sleep(0.02);
                self::ask($redis, $said);
                $database->release($held);
            });
        });

        self::assertCount(1, $said);
        self::assertMatchesRegularExpression(
            "/^No connection available within 0\\.1s \\(pool 'redis\\.default': 1\\/1, waiting: \\d+, worker \\d+\\)\\."
            . " Its connections: 1\\) POST \\/members \\(coroutine \\d+\\) holds it \\(0\\.1\\ds\\), waits for 'database\\.main' \\(0\\.1\\ds\\), in Swoole\\\\Coroutine\\\\Channel::pop at Pool\\.php:\\d+\\./",
            $said[0],
        );
    }

    #[Test]
    public function whoeverWaitsHereWhileItHoldsAnotherIsNamedAndWhoeverHoldsNothingIsNot(): void
    {
        $said = [];

        \Co\run(function () use (&$said): void {
            $holdings = $this->holdings();
            $redis = $this->pool('redis.default', $holdings, 1.0);
            $database = $this->pool('database.main', $holdings, 0.1);

            $this->work('GET /drive', static function () use ($database): void {
                $held = $database->borrow();
                Coroutine::sleep(0.25);
                $database->release($held);
            });
            $this->work('GET /chat', static function () use ($database, &$said): void {
                Coroutine::sleep(0.02);
                self::ask($database, $said);
            });
            $this->work('POST /chat/window', static function () use ($redis, $database, &$said): void {
                $held = $redis->borrow();
                Coroutine::sleep(0.01);
                self::ask($database, $said);
                $redis->release($held);
            });
        });

        self::assertStringContainsString("Its connections: 1) GET /drive (coroutine", $said[0]);
        self::assertStringContainsString("Waiting for it while they hold another: 1) POST /chat/window (coroutine", $said[0]);
        self::assertStringContainsString("holds 'redis.default'", $said[0]);
        self::assertStringNotContainsString('GET /chat ', $said[0]);
    }

    /**
     * The first that runs out sees who holds what; those right after it tell the same, and a crowd is counted, not listed.
     */
    #[Test]
    public function aCrowdThatRunsOutTogetherTellsOnePictureAndNamesOnlySome(): void
    {
        $said = [];
        $started = 0.0;

        \Co\run(function () use (&$said, &$started): void {
            $holdings = $this->holdings();
            $database = $this->pool('database.main', $holdings, 0.3);
            $others = new Pool(new FakeConnector(), new PoolConfig(minConnections: 0, maxConnections: 1000, idleCheckInterval: 0.0), 'redis.default', $holdings);

            $this->work('GET /drive', static function () use ($database): void {
                $held = $database->borrow();
                Coroutine::sleep(1.0);
                $database->release($held);
            });

            foreach (range(1, 600) as $ignored) {
                $this->work('POST /crowd', static function () use ($database, $others, &$said): void {
                    $held = $others->borrow();
                    self::ask($database, $said);
                    $others->release($held);
                });
            }

            $started = microtime(true);
        });

        self::assertCount(600, $said);
        self::assertLessThan(1.6, microtime(true) - $started, 'telling it holds the worker for no time worth naming');
        self::assertSame(20, substr_count($said[0], 'POST /crowd'));
        self::assertMatchesRegularExpression('/; 21\) and \d+ more\.$/', $said[0]);
        self::assertStringContainsString('1) GET /drive (coroutine', $said[599]);
    }

    #[Test]
    public function aConnectionStillBeingOpenedOrCleanedIsToldAsThat(): void
    {
        $said = [];

        \Co\run(function () use (&$said): void {
            $opening = new FakeConnector();
            $opening->connectDelay = 0.2;
            $cleaning = new FakeConnector();
            $cleaning->resetDelay = 0.2;

            foreach (['opening' => $opening, 'cleaning' => $cleaning] as $name => $connector) {
                $pool = $this->pool($name, $this->holdings(), 0.05, $connector);
                $this->work('GET /first', static fn() => $pool->release($pool->borrow()));
                $this->work('GET /second', static function () use ($pool, &$said): void {
                    Coroutine::sleep(0.02);
                    self::ask($pool, $said);
                });
            }
        });

        self::assertCount(2, $said);
        self::assertStringContainsString("'cleaning': 1/1", implode($said));
        self::assertStringContainsString('GET /first', $said[0]);
        self::assertStringContainsString('cleans it', implode($said));
        self::assertStringContainsString('opens it', implode($said));
    }

    #[Test]
    public function aPoolOnItsOwnTellsItsHoldersWithNoNameAndNoWork(): void
    {
        $said = [];

        \Co\run(static function () use (&$said): void {
            $pool = new Pool(new FakeConnector(), new PoolConfig(minConnections: 1, maxConnections: 1, borrowTimeout: 0.05, idleCheckInterval: 0.0));
            $held = $pool->borrow();
            self::ask($pool, $said);
            $pool->release($held);
            $pool->release($pool->borrow());
        });

        self::assertCount(1, $said);
        self::assertStringContainsString('(pool: 1/1, waiting: ', $said[0]);
        self::assertStringContainsString('1) unnamed work (coroutine ', $said[0]);
    }

    #[Test]
    public function nothingIsKeptOfConnectionsThatWentBack(): void
    {
        \Co\run(function (): void {
            $holdings = $this->holdings();
            $connector = new FakeConnector();
            $pool = $this->pool('one', $holdings, 1.0, $connector);

            $pool->release($pool->borrow());
            $pool->discard($pool->borrow());
            $connector->resetResult = false;
            $pool->release($pool->borrow());

            self::assertSame([], $holdings->of('one'));
            self::assertSame([], $holdings->waitingWhileHolding('one'));
        });
    }

    /**
     * @param list<string> $said
     */
    private static function ask(Pool $pool, array &$said): void
    {
        try {
            $pool->release($pool->borrow());
        } catch (BorrowTimeoutException $timeout) {
            $said[] = $timeout->getMessage();
        }
    }

    private function holdings(): Holdings
    {
        return new Holdings(fn(): string|null => $this->works[Coroutine::getCid()] ?? null);
    }

    private function pool(string $name, Holdings $holdings, float $timeout, FakeConnector $connector = new FakeConnector()): Pool
    {
        return new Pool($connector, new PoolConfig(minConnections: 0, maxConnections: 1, borrowTimeout: $timeout, idleCheckInterval: 0.0), $name, $holdings);
    }

    private function work(string $name, \Closure $run): void
    {
        Coroutine::create(function () use ($name, $run): void {
            $this->works[Coroutine::getCid()] = $name;
            $run();
        });
    }
}
