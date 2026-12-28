<?php

declare(strict_types=1);

namespace PHPdot\Pool\Tests\Integration;

use PHPdot\Pool\Exception\BorrowTimeoutException;
use PHPdot\Pool\Holdings;
use PHPdot\Pool\LongWait;
use PHPdot\Pool\Pool;
use PHPdot\Pool\PoolConfig;
use PHPdot\Pool\Tests\Fixtures\FakeConnector;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Timer;

final class PoolLongWaitTest extends TestCase
{
    /**
     * @var list<LongWait>
     */
    private array $told = [];

    #[Test]
    public function whoeverWaitsTooLongIsToldWithThePictureOfThatMomentAndNotOfItsEnd(): void
    {
        $crossedAt = 0.0;

        \Co\run(function () use (&$crossedAt): void {
            $pool = $this->pool(0.1);

            Coroutine::create(static function () use ($pool): void {
                $held = $pool->borrow();
                Coroutine::sleep(0.3);
                $pool->release($held);
            });

            $crossedAt = microtime(true) + 0.1;
            $pool->release($pool->borrow());
        });

        self::assertCount(1, $this->told);
        $wait = $this->told[0];
        self::assertSame('database.main', $wait->pool);
        self::assertEqualsWithDelta($crossedAt, $wait->at, 0.05);
        self::assertEqualsWithDelta(0.1, $wait->waited, 0.05);
        self::assertSame([1, 1, 1, 1], [$wait->crossed, $wait->waiting, $wait->total, $wait->max]);
        self::assertCount(1, $wait->holders);
        self::assertStringContainsString('GET /drive (coroutine', $wait->holders[0]);
        self::assertStringContainsString('holds it (0.1', $wait->holders[0]);
        self::assertStringContainsString('in Swoole\\Coroutine::sleep', $wait->holders[0]);
        self::assertSame([], $wait->waiters);
    }

    #[Test]
    public function aCrowdOfOneSecondIsOnePictureWithHowManyCrossed(): void
    {
        \Co\run(function (): void {
            $pool = $this->pool(0.05);

            Coroutine::create(static function () use ($pool): void {
                $held = $pool->borrow();
                Coroutine::sleep(0.4);
                $pool->release($held);
            });

            foreach (range(1, 40) as $nth) {
                Coroutine::create(static function () use ($pool, $nth): void {
                    Coroutine::sleep($nth / 200);
                    $pool->release($pool->borrow());
                });
            }
        });

        self::assertCount(1, $this->told);
        self::assertSame(40, $this->told[0]->crossed);
        self::assertLessThan(40, $this->told[0]->waiting, 'the picture is of the first that crossed');
    }

    #[Test]
    public function theNextSecondHasAPictureOfItsOwn(): void
    {
        \Co\run(function (): void {
            $pool = $this->pool(0.05);

            foreach ([0.001, 1.3] as $later) {
                Coroutine::create(static function () use ($pool, $later): void {
                    Coroutine::sleep($later);
                    $held = $pool->borrow();
                    Coroutine::sleep(0.2);
                    $pool->release($held);
                });
                Coroutine::create(static function () use ($pool, $later): void {
                    Coroutine::sleep($later + 0.02);
                    $pool->release($pool->borrow());
                });
            }
        });

        self::assertSame([1, 1], array_map(static fn(LongWait $wait): int => $wait->crossed, $this->told));
        self::assertGreaterThan(1.0, $this->told[1]->at - $this->told[0]->at);
    }

    #[Test]
    public function aShortWaitWritesNothingAndLeavesNoTimer(): void
    {
        $left = null;

        \Co\run(function () use (&$left): void {
            $pool = $this->pool(0.25);
            $held = $pool->borrow();
            $timers = self::timers();

            Coroutine::create(static function () use ($pool): void {
                $pool->release($pool->borrow());
            });
            Coroutine::sleep(0.03);
            self::assertSame($timers + 1, self::timers(), 'one timer stands beside the wait');
            $pool->release($held);
            Coroutine::sleep(0.01);
            $left = self::timers() - $timers;
        });

        self::assertSame(0, $left);
        self::assertSame([], $this->told);
    }

    #[Test]
    public function zeroTellsNothingAndCostsNoTimer(): void
    {
        \Co\run(function (): void {
            $pool = $this->pool(0.0);
            $held = $pool->borrow();
            $timers = self::timers();
            Coroutine::create(static fn() => $pool->release($pool->borrow()));
            Coroutine::sleep(0.05);
            self::assertSame($timers, self::timers());
            $pool->release($held);
            Coroutine::sleep(0.01);
            self::assertGreaterThan(0.04, $pool->takeLongestWait());
        });

        self::assertSame([], $this->told);
    }

    /**
     * The picture is taken beside the wait: whoever came first still gets the connection first.
     */
    #[Test]
    public function whoeverIsToldOfKeepsItsPlaceInTheLine(): void
    {
        $order = [];

        \Co\run(function () use (&$order): void {
            $pool = $this->pool(0.05);
            $held = $pool->borrow();

            foreach (['first' => 0.0, 'second' => 0.08, 'third' => 0.1] as $name => $later) {
                Coroutine::create(static function () use ($pool, $name, $later, &$order): void {
                    Coroutine::sleep(0.001 + $later);
                    $connection = $pool->borrow();
                    $order[] = $name;
                    Coroutine::sleep(0.01);
                    $pool->release($connection);
                });
            }

            Coroutine::sleep(0.2);
            $pool->release($held);
        });

        self::assertSame(['first', 'second', 'third'], $order);
        self::assertSame(3, $this->told[0]->crossed);
    }

    /**
     * The timer cannot ring while the worker computes: the wait is over before it does, and is told all the same.
     */
    #[Test]
    public function aWaitInAWorkerTooBusyForItsTimersIsToldWhenItIsOver(): void
    {
        \Co\run(function (): void {
            $pool = $this->pool(0.1);
            $held = $pool->borrow();
            Coroutine::create(static fn() => $pool->release($pool->borrow()));
            Coroutine::sleep(0.01);
            $until = microtime(true) + 0.3;

            while (microtime(true) < $until) {
                hash('sha256', 'busy');
            }

            $pool->release($held);
        });

        self::assertCount(1, $this->told);
        self::assertGreaterThan(0.25, $this->told[0]->waited);
    }

    #[Test]
    public function theLongestWaitIsGivenOnceAndCountsOneThatStillLasts(): void
    {
        \Co\run(function (): void {
            $pool = $this->pool(0.0);
            $held = $pool->borrow();
            Coroutine::create(static fn() => $pool->release($pool->borrow()));
            Coroutine::sleep(0.05);
            self::assertEqualsWithDelta(0.05, $pool->takeLongestWait(), 0.03);
            $pool->release($held);
            Coroutine::sleep(0.01);
            self::assertGreaterThan(0.04, $pool->takeLongestWait());
            self::assertSame(0.0, $pool->takeLongestWait());
        });
    }

    #[Test]
    public function anExitingWorkerTellsWhatItSawAndKeepsNoTimer(): void
    {
        $took = microtime(true);

        \Co\run(function (): void {
            $pool = $this->pool(0.05);
            $held = $pool->borrow();
            Coroutine::create(static function () use ($pool): void {
                try {
                    $pool->release($pool->borrow());
                } catch (BorrowTimeoutException) {
                }
            });
            Coroutine::sleep(0.1);
            $pool->drain();
            self::assertCount(1, $this->told);
            self::assertSame(0, self::timers());
            $pool->release($held);
        });

        self::assertLessThan(0.9, microtime(true) - $took);
    }

    private function pool(float $warnAfter): Pool
    {
        return new Pool(
            new FakeConnector(),
            new PoolConfig(minConnections: 0, maxConnections: 1, borrowTimeout: 0.6, idleCheckInterval: 0.0, warnAfter: $warnAfter),
            'database.main',
            new Holdings(static fn(): string => 'GET /drive'),
            function (LongWait $wait): void {
                $this->told[] = $wait;
            },
        );
    }

    private static function timers(): int
    {
        return iterator_count(Timer::list());
    }
}
