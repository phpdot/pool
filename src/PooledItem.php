<?php

declare(strict_types=1);

/**
 * Internal wrapper pairing a connection with its last-released and creation timestamps.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Pool;

final class PooledItem
{
    /**
     * Pair a pooled connection with its last-released timestamp and the moment it was created.
     *
     * @param object $connection
     * @param float $lastReleasedAt
     * @param float $createdAt When the connection was opened; its lifetime counts from here
     */
    public function __construct(
        public readonly object $connection,
        public float $lastReleasedAt,
        public readonly float $createdAt,
    ) {}
}
