<?php

declare(strict_types=1);

/**
 * Who has every connection of a worker's pools, and who waits for one: the unit of work, since when, and what else it
 * has or waits for in the other pools of the same worker.
 *
 * Kept while connections move, a few array writes each, and read only when a wait runs out: a pool that is empty
 * says nothing of why, and two pools that wait for each other look, from either one, like load.
 *
 * @internal
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Pool;

use Closure;
use Swoole\Coroutine;

final class Holdings
{
    public const string HOLDS = 'holds';

    public const string OPENS = 'opens';

    public const string CHECKS = 'checks';

    public const string CLEANS = 'cleans';

    public const string WAITS = 'waits for';

    /**
     * Seconds one picture of a pool answers for: waits that run out together tell the same one, taken at the first,
     * since those after it would only see the others already letting go, and hundreds of them cost no more than one.
     */
    private const float SAME_MOMENT = 0.25;

    /**
     * How many that wait while holding another are named; past it only their number is said.
     */
    private const int WAITERS_NAMED = 20;

    /**
     * @var array<int, array{pool: string, does: string, since: float, coroutine: int, work: string|null}>
     */
    private array $entries = [];

    /**
     * @var array<int, array<int, true>> The entries of each coroutine, so what else one has is found without the others
     */
    private array $byCoroutine = [];

    /**
     * @var array<string, array{at: float, holders: list<string>, waiters: list<string>}>
     */
    private array $pictures = [];

    private int $last = 0;

    /**
     * @param Closure(): (string|null)|null $work Names the unit of work the current coroutine runs
     */
    public function __construct(
        private readonly Closure|null $work = null,
    ) {}

    /**
     * Note that the current coroutine does this with one connection of the pool, until end() is given what it returns.
     */
    public function begin(string $pool, string $does, float|null $since = null): int
    {
        $coroutine = Coroutine::getCid();
        $this->entries[++$this->last] = [
            'pool' => $pool,
            'does' => $does,
            'since' => $since ?? microtime(true),
            'coroutine' => $coroutine,
            'work' => $this->work === null ? null : ($this->work)(),
        ];
        $this->byCoroutine[$coroutine][$this->last] = true;

        return $this->last;
    }

    /**
     * Note that the same connection is now in another state, from this moment on.
     */
    public function become(int $entry, string $does): void
    {
        if (isset($this->entries[$entry])) {
            $this->entries[$entry]['does'] = $does;
            $this->entries[$entry]['since'] = microtime(true);
        }
    }

    public function end(int $entry): void
    {
        if (!isset($this->entries[$entry])) {
            return;
        }

        $coroutine = $this->entries[$entry]['coroutine'];
        unset($this->entries[$entry], $this->byCoroutine[$coroutine][$entry]);

        if ($this->byCoroutine[$coroutine] === []) {
            unset($this->byCoroutine[$coroutine]);
        }
    }

    /**
     * Who has the pool's connections and who waits for one while holding another's, as it stood when the first of the
     * waits that run out together did.
     *
     * @return array{holders: list<string>, waiters: list<string>}
     */
    public function picture(string $pool): array
    {
        $now = microtime(true);
        $last = $this->pictures[$pool] ?? null;

        if ($last === null || $now - $last['at'] >= self::SAME_MOMENT) {
            $last = $this->pictures[$pool] = ['at' => $now, 'holders' => $this->of($pool), 'waiters' => $this->waitingWhileHolding($pool)];
        }

        return ['holders' => $last['holders'], 'waiters' => $last['waiters']];
    }

    /**
     * One line for each connection of the pool that is not idle: who has it, since when, what else that one has or
     * waits for, and where it stands.
     *
     * @return list<string>
     */
    public function of(string $pool): array
    {
        $lines = [];

        foreach ($this->entries as $entry => $held) {
            if ($held['pool'] === $pool && $held['does'] !== self::WAITS) {
                $lines[] = $this->line($entry);
            }
        }

        return $lines;
    }

    /**
     * One line for each that waits for the pool while it has a connection of another: what a wait of two pools for
     * each other shows, and mere load does not.
     *
     * @return list<string>
     */
    public function waitingWhileHolding(string $pool): array
    {
        $lines = [];
        $more = 0;

        foreach ($this->entries as $entry => $held) {
            if ($held['pool'] !== $pool || $held['does'] !== self::WAITS || $this->others($entry) === []) {
                continue;
            }

            if (count($lines) < self::WAITERS_NAMED) {
                $lines[] = $this->line($entry);
            } else {
                $more++;
            }
        }

        if ($more > 0) {
            $lines[] = "and {$more} more";
        }

        return $lines;
    }

    private function line(int $entry): string
    {
        $held = $this->entries[$entry];
        $clauses = [$this->clause($entry, 'it')];

        foreach ($this->others($entry) as $other) {
            $clauses[] = $this->clause($other, "'" . $this->entries[$other]['pool'] . "'");
        }

        return ($held['work'] ?? 'unnamed work') . ' (coroutine ' . $held['coroutine'] . ') ' . implode(', ', $clauses) . $this->stands($held['coroutine']);
    }

    private function clause(int $entry, string $what): string
    {
        return sprintf('%s %s (%.2fs)', $this->entries[$entry]['does'], $what, microtime(true) - $this->entries[$entry]['since']);
    }

    /**
     * What else the same coroutine has or waits for.
     *
     * @return list<int>
     */
    private function others(int $entry): array
    {
        $coroutine = $this->entries[$entry]['coroutine'];

        return $coroutine < 0 ? [] : array_values(array_filter(
            array_keys($this->byCoroutine[$coroutine] ?? []),
            static fn(int $other): bool => $other !== $entry,
        ));
    }

    /**
     * The call the coroutine is stopped in, which names a wait that is for no pool at all: a query, a lock, a lost peer.
     */
    private function stands(int $coroutine): string
    {
        if ($coroutine < 0 || $coroutine === Coroutine::getCid() || !Coroutine::exists($coroutine)) {
            return '';
        }

        $trace = Coroutine::getBackTrace($coroutine, DEBUG_BACKTRACE_IGNORE_ARGS, 1);
        $frame = is_array($trace) ? ($trace[0] ?? null) : null;

        if (!is_array($frame)) {
            return '';
        }

        $class = is_string($frame['class'] ?? null) ? $frame['class'] . '::' : '';
        $function = is_string($frame['function'] ?? null) ? $frame['function'] : '';
        $file = is_string($frame['file'] ?? null) ? basename($frame['file']) : '';
        $line = is_int($frame['line'] ?? null) ? $frame['line'] : 0;

        return ", in {$class}{$function}" . ($file === '' ? '' : " at {$file}:{$line}");
    }
}
