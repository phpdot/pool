<?php

declare(strict_types=1);

/**
 * Pool configuration. Immutable.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Pool;

use PHPdot\Container\Attribute\Config;
use PHPdot\Pool\Exception\PoolException;

#[Config('pool')]
final readonly class PoolConfig
{
    /**
     * Immutable pool tuning: sizing, timeouts, idle cleanup, heartbeat, and borrow/return validation.
     *
     * @param int $minConnections Pre-created on init. Pool never shrinks below this. Default: 2.
     * @param int $maxConnections Hard limit per worker. Default: 10.
     * @param float $borrowTimeout Seconds to wait when pool exhausted. Default: 3.0.
     * @param float $maxIdleTime Seconds before idle cleanup. 0.0 = disabled. Default: 300.0.
     * @param float $idleCheckInterval Seconds between idle cleanup runs. Default: 30.0.
     * @param float $heartbeatInterval Seconds between heartbeat checks. 0.0 = disabled. Default: 0.0.
     * @param float $validateOnBorrowAfterIdle TTL gate for the `isAlive()` borrow check.
     *                                         Positive: validate only after that many idle seconds.
     *                                         0.0: validate every borrow. Negative: disabled. Default: 5.0.
     * @param bool $validateOnReturn When true (default), `isAlive()` on release closes
     *                               dead connections instead of re-pooling them, so a connection whose
     *                               command threw (a Redis blip, a killed server) can't be handed back
     *                               out before the idle gate catches it. Set false only when `isAlive()`
     *                               is expensive.
     * @param float $maxLifetime Seconds a connection lives from its creation before it is retired: closed when it
     *                           is released or found idle past it, never while borrowed, and replaced. A server, a
     *                           proxy or a firewall drops long-lived connections on its own clock; retiring them first
     *                           keeps that drop from reaching a borrower. 0.0 = never. Default: 1800.0.
     * @param float $warnAfter Seconds somebody may wait for a connection before a warning says who holds them all,
     *                         while the wait still lasts. 0.0 = never. Default: 0.25.
     */
    public function __construct(
        public int $minConnections = 2,
        public int $maxConnections = 10,
        public float $borrowTimeout = 3.0,
        public float $maxIdleTime = 300.0,
        public float $idleCheckInterval = 30.0,
        public float $heartbeatInterval = 0.0,
        public float $validateOnBorrowAfterIdle = 5.0,
        public bool $validateOnReturn = true,
        public float $maxLifetime = 1800.0,
        public float $warnAfter = 0.25,
    ) {
        if ($minConnections > $maxConnections) {
            throw new PoolException(
                "Pool configuration: minConnections ({$minConnections}) cannot exceed maxConnections ({$maxConnections})",
            );
        }

        if ($maxLifetime < 0.0) {
            throw new PoolException("Pool configuration: maxLifetime ({$maxLifetime}) cannot be negative");
        }

        if ($warnAfter < 0.0) {
            throw new PoolException("Pool configuration: warnAfter ({$warnAfter}) cannot be negative");
        }
    }
}
