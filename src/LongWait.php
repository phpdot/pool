<?php

declare(strict_types=1);

/**
 * What stood in a pool at the moment somebody had waited too long for a connection of it, and how many more crossed
 * the same line within the second after.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Pool;

final readonly class LongWait
{
    /**
     * @param string $pool The pool's name
     * @param float $at When the picture was taken
     * @param float $waited Seconds the first that crossed had waited then
     * @param int $crossed How many crossed within the second, the first among them
     * @param int $waiting How many waited at that moment
     * @param int $total Connections the pool had open then
     * @param int $max The most it may have
     * @param list<string> $holders One line for each connection that is not idle
     * @param list<string> $waiters One line for each that waits here while it has a connection of another pool
     */
    public function __construct(
        public string $pool,
        public float $at,
        public float $waited,
        public int $crossed,
        public int $waiting,
        public int $total,
        public int $max,
        public array $holders,
        public array $waiters,
    ) {}

    public function crossedBy(int $crossed): self
    {
        return clone($this, ['crossed' => $crossed]);
    }
}
