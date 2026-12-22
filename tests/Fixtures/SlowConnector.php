<?php

declare(strict_types=1);

namespace PHPdot\Pool\Tests\Fixtures;

use PHPdot\Contracts\Pool\ConnectorInterface;
use Swoole\Coroutine;

/**
 * A connector whose connect() yields, as a real network connect does, so other coroutines run while it waits.
 */
final class SlowConnector implements ConnectorInterface
{
    public int $createCount = 0;

    public int $resetCount = 0;

    public function connect(): object
    {
        Coroutine::sleep(0.01);
        $this->createCount++;

        return new FakeConnection();
    }

    public function isAlive(object $connection): bool
    {
        return true;
    }

    public function reset(object $connection): bool
    {
        $this->resetCount++;

        return true;
    }

    public function close(object $connection): void {}
}
