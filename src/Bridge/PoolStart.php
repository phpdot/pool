<?php

declare(strict_types=1);

/**
 * Builds the worker's pool registry as the worker starts, so the worker holds its one registry from its first moment
 * and PoolDrain drains that same registry as the worker exits. Each pool opens on its first borrow, when its
 * connector is named.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Pool\Bridge;

use PHPdot\Pool\PoolRegistry;
use PHPdot\Server\Attribute\ServerListener;
use PHPdot\Server\Event\WorkerStarted;
use Psr\Container\ContainerInterface;

#[ServerListener]
final readonly class PoolStart
{
    /**
     * @param ContainerInterface $container Builds the registry, once for the worker
     */
    public function __construct(
        private ContainerInterface $container,
    ) {}

    /**
     * @param WorkerStarted $event The worker that started
     *
     * @return void
     */
    public function __invoke(WorkerStarted $event): void
    {
        $this->container->get(PoolRegistry::class);
    }
}
