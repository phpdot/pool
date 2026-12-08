<?php

declare(strict_types=1);

/**
 * Drains every pool when a worker starts exiting. A pool's maintenance timers keep the
 * worker's event loop alive, so without this an exiting worker waits out the server's
 * shutdown window and is killed, and a reload is slow.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Pool\Bridge;

use PHPdot\Pool\PoolRegistry;
use PHPdot\Server\Attribute\ServerListener;
use PHPdot\Server\Event\WorkerExiting;

#[ServerListener]
final readonly class PoolDrain
{
    public function __construct(
        private PoolRegistry $pools,
    ) {}

    public function __invoke(WorkerExiting $event): void
    {
        $this->pools->drainAll();
    }
}
