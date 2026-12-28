<?php

declare(strict_types=1);

/**
 * Watches the waits of one pool: tells of those that take too long while they still last, and keeps the longest.
 *
 * A timer stands beside each wait and never touches it: a wait that ended to look around and was asked again would go
 * to the end of the line. The picture is taken when the first crosses, and told when the second is over, with how many
 * crossed in it: a crowd is one line and not hundreds.
 *
 * @internal
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Pool;

use Closure;
use Swoole\Timer;

final class WaitWatch
{
    /**
     * Seconds that are told together.
     */
    private const float TOLD_EVERY = 1.0;

    /**
     * @var array<int, float> When each wait that still lasts began
     */
    private array $since = [];

    /**
     * @var array<int, int> The timer beside each wait that has not crossed yet
     */
    private array $timers = [];

    private float $longest = 0.0;

    private LongWait|null $picture = null;

    private int $crossed = 0;

    private int|null $telling = null;

    private bool $stopped = false;

    private int $last = 0;

    /**
     * @param float $after Seconds a wait may last before it is told; 0.0 tells none
     * @param Closure(float): LongWait $look What stands in the pool now, for one that has waited that long
     * @param (Closure(LongWait): mixed)|null $tell Null for a pool nobody listens to
     */
    public function __construct(
        private readonly float $after,
        private readonly Closure $look,
        private readonly Closure|null $tell,
    ) {}

    /**
     * @return int What `end()` is told
     */
    public function begin(float $since): int
    {
        $wait = ++$this->last;
        $this->since[$wait] = $since;

        if (!$this->tells()) {
            return $wait;
        }

        $timer = Timer::after(max(1, (int) ceil(($since + $this->after - microtime(true)) * 1000)), function () use ($wait): void {
            unset($this->timers[$wait]);
            $this->cross($wait);
        });

        if ($timer !== false) {
            $this->timers[$wait] = $timer;
        }

        return $wait;
    }

    /**
     * A worker too busy to run its timers finds the wait over before the timer rang: it is told now, since that is the
     * very moment nobody else would tell of.
     */
    public function end(int $wait): void
    {
        $waited = microtime(true) - $this->since[$wait];

        if (isset($this->timers[$wait])) {
            Timer::clear($this->timers[$wait]);
            unset($this->timers[$wait]);

            if ($waited >= $this->after && $this->tells()) {
                $this->cross($wait);
            }
        }

        $this->longest = max($this->longest, $waited);
        unset($this->since[$wait]);
    }

    /**
     * The longest wait since this was last asked, one that still lasts among them.
     */
    public function takeLongest(): float
    {
        $now = microtime(true);
        $longest = $this->longest;
        $this->longest = 0.0;

        foreach ($this->since as $since) {
            $longest = max($longest, $now - $since);
        }

        return $longest;
    }

    /**
     * Tell what is still to be told and leave no timer behind, which would hold an exiting worker open.
     */
    public function stop(): void
    {
        $this->stopped = true;

        foreach ($this->timers as $timer) {
            Timer::clear($timer);
        }

        $this->timers = [];

        if ($this->telling !== null) {
            Timer::clear($this->telling);
            $this->told();
        }
    }

    private function tells(): bool
    {
        return $this->tell !== null && $this->after > 0.0 && !$this->stopped;
    }

    private function cross(int $wait): void
    {
        $this->crossed++;

        if ($this->picture !== null) {
            return;
        }

        $this->picture = ($this->look)(microtime(true) - $this->since[$wait]);
        $telling = Timer::after((int) (self::TOLD_EVERY * 1000), $this->told(...));

        if ($telling === false) {
            $this->told();

            return;
        }

        $this->telling = $telling;
    }
    private function told(): void
    {
        $picture = $this->picture;
        $crossed = $this->crossed;
        $this->telling = null;
        $this->picture = null;
        $this->crossed = 0;

        if ($picture !== null && $this->tell !== null) {
            ($this->tell)($picture->crossedBy($crossed));
        }
    }
}
