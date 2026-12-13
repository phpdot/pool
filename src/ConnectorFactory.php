<?php

declare(strict_types=1);

/**
 * A pool's connector built by its client package rather than reflected from a class: the connection's own block,
 * whose `pool` key sizes the pool, and the closure that builds the connector from the rest of that block.
 *
 * It is how a client with several named connections, each of a different shape (a database's `connections.<name>`),
 * gives the registry one pool per name without a config section laid out for the registry.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Pool;

use Closure;
use PHPdot\Contracts\Pool\ConnectorInterface;
use Psr\Container\ContainerInterface;

final readonly class ConnectorFactory
{
    /**
     * @param array<string, mixed> $block The connection's block; its `pool` key sizes the pool
     * @param Closure(array<string, mixed>, ContainerInterface): ConnectorInterface $build Builds the connector from the block, `pool`
     *                                                                                     removed, with the container for what it needs beside it (a tracer)
     */
    public function __construct(
        public array $block,
        public Closure $build,
    ) {}
}
