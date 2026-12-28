<?php

declare(strict_types=1);

/**
 * Builds the worker's pool registry as the worker starts, so the worker holds its one registry from its first moment
 * and PoolDrain drains that same registry as the worker exits. Each pool opens on its first borrow, when its
 * connector is named.
 *
 * The registry learns here which worker of which server it is in, and gives the server's round of numbers what its
 * pools carry.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Pool\Bridge;

use PHPdot\Contracts\Server\WorkerNumbersInterface;
use PHPdot\Pool\PoolRegistry;
use PHPdot\Server\Attribute\ServerListener;
use PHPdot\Server\Cluster\Heartbeat;
use PHPdot\Server\Config\HttpServerConfig;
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
        $pools = $this->container->get(PoolRegistry::class);
        $http = $this->container->has(HttpServerConfig::class) ? $this->container->get(HttpServerConfig::class) : null;

        if (!$pools instanceof PoolRegistry) {
            return;
        }

        $pools->standsIn(Heartbeat::identity($event->server->config(), $http instanceof HttpServerConfig ? $http : new HttpServerConfig()), $event->workerId);

        $numbers = $this->container->has(WorkerNumbersInterface::class) ? $this->container->get(WorkerNumbersInterface::class) : null;

        if ($numbers instanceof WorkerNumbersInterface) {
            $numbers->source('pools', $pools->numbers(...));
        }
    }
}
