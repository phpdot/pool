<?php

declare(strict_types=1);

/**
 * All maxConnections are borrowed and no one released within borrowTimeout.
 *
 * It names its pool and who has every connection of it, in the message: a log keeps the message, and this is known
 * at no other moment.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Pool\Exception;

final class BorrowTimeoutException extends PoolException
{
    /**
     * @param list<string> $holders One line for each connection that is not idle
     * @param list<string> $waiters One line for each that waits here while it has a connection of another pool
     */
    public static function after(float $seconds, string $pool, int $total, int $max, int $waiting, array $holders, array $waiters): self
    {
        $message = sprintf(
            "No connection available within %.1fs (pool%s: %d/%d, waiting: %d, worker %d).",
            $seconds,
            $pool === '' ? '' : " '{$pool}'",
            $total,
            $max,
            $waiting,
            (int) getmypid(),
        );

        if ($holders !== []) {
            $message .= ' Its connections: ' . self::numbered($holders) . '.';
        }

        if ($waiters !== []) {
            $message .= ' Waiting for it while they hold another: ' . self::numbered($waiters) . '.';
        }

        return new self($message);
    }

    /**
     * @param list<string> $lines
     */
    private static function numbered(array $lines): string
    {
        return implode('; ', array_map(static fn(int $at, string $line): string => ($at + 1) . ') ' . $line, array_keys($lines), $lines));
    }
}
