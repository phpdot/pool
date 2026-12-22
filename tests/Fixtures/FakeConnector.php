<?php

declare(strict_types=1);

namespace PHPdot\Pool\Tests\Fixtures;

use PHPdot\Contracts\Pool\ConnectorInterface;
use Swoole\Coroutine;

final class FakeConnector implements ConnectorInterface
{
    public int $createCount = 0;

    public int $closeCount = 0;

    public int $isAliveCount = 0;

    public int $resetCount = 0;

    public bool $aliveResult = true;

    public bool $resetResult = true;

    /**
     * Seconds reset() waits, as a server round trip does, so other coroutines run meanwhile.
     */
    public float $resetDelay = 0.0;

    /**
     * Seconds isAlive() waits, as a ping does.
     */
    public float $aliveDelay = 0.0;

    /**
     * Seconds connect() waits, as a handshake does.
     */
    public float $connectDelay = 0.0;

    /**
     * @var list<string> The connector methods called on returned connections, in order
     */
    public array $calls = [];

    public bool $failOnConnect = false;

    public function connect(): object
    {
        if ($this->failOnConnect) {
            throw new \RuntimeException('Connection failed');
        }

        if ($this->connectDelay > 0.0) {
            \Swoole\Coroutine::sleep($this->connectDelay);
        }

        $this->createCount++;

        return new FakeConnection();
    }

    public function isAlive(object $connection): bool
    {
        $this->isAliveCount++;
        $this->calls[] = 'isAlive';

        if ($this->aliveDelay > 0.0) {
            Coroutine::sleep($this->aliveDelay);
        }

        return $this->aliveResult;
    }

    public function reset(object $connection): bool
    {
        $this->resetCount++;
        $this->calls[] = 'reset';

        if ($this->resetDelay > 0.0) {
            Coroutine::sleep($this->resetDelay);
        }

        return $this->resetResult;
    }

    public function close(object $connection): void
    {
        $this->closeCount++;

        if ($connection instanceof FakeConnection) {
            $connection->closed = true;
        }
    }
}
