# phpdot/pool

Generic, coroutine-safe connection pool for Swoole. Holds objects of any type behind a
`Swoole\Coroutine\Channel`, so borrowing and releasing are lock-free at the C level. Creates
connections up to a cap, reaps idle ones, optionally heartbeats them, validates on borrow and
return, and prevents leaks and cross-coroutine sharing — created in `onWorkerStart`, closed in
`onWorkerStop`.

## Table of Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
  - [Define a Connector](#define-a-connector)
  - [Create and Initialize](#create-and-initialize)
  - [Borrow and Release](#borrow-and-release)
  - [Long waits](#long-waits)
  - [Discard](#discard)
  - [Configuration](#configuration)
  - [Idle Cleanup](#idle-cleanup)
  - [Heartbeat](#heartbeat)
  - [Validate on Borrow and Return](#validate-on-borrow-and-return)
  - [Stats](#stats)
  - [Shutdown and Draining](#shutdown-and-draining)
  - [Framework Wiring](#framework-wiring)
- [Architecture](#architecture)
- [Testing](#testing)
- [License](#license)

## Requirements

| Requirement | Constraint |
|---|---|
| PHP | `>= 8.5` |
| `ext-swoole` | `>= 6.2` |
| `phpdot/config` | `^0.7` |
| `phpdot/contracts` | `^0.7` |
| `psr/container` | `^2.0` |

## Installation

```bash
composer require phpdot/pool
```

## Usage

### Define a Connector

The pool does not know what it pools. A connector — implementing
`PHPdot\Contracts\Pool\ConnectorInterface` (shipped by `phpdot/contracts`) — tells it how to
create, health-check, clean, and close the underlying object.

```php
use PHPdot\Contracts\Pool\ConnectorInterface;

final class RedisConnector implements ConnectorInterface
{
    public function connect(): object
    {
        $redis = new \Redis();
        $redis->connect('127.0.0.1', 6379);

        return $redis;
    }

    public function isAlive(object $connection): bool
    {
        return $connection->ping() === true; // lightweight server round-trip
    }

    public function reset(object $connection): bool
    {
        $connection->discard();             // drop a MULTI the borrower left open
        $connection->select(0);             // and any database it switched to

        return $connection->isConnected();  // false: lost, the pool closes it
    }

    public function close(object $connection): void
    {
        $connection->close();
    }
}
```

The four methods:

- `connect()` builds a connection ready to use.
- `isAlive()` only checks. It should be a single cheap round-trip (e.g. `PING`, `SELECT 1`); only a
  server-side check catches connections killed by idle timeouts, firewall drops, or restarts.
- `reset()` puts a returned connection back as a fresh borrower expects it: what the last borrower
  left (an open transaction, session settings, a switched database) is undone, so the next
  borrower never inherits it. It must not throw; `false` means it could not be cleaned, and the
  pool closes it.
- `close()` destroys it; it must not throw.

### Create and Initialize

The first `borrow()` initialises the pool — `minConnections` are created and the maintenance
timers start, inside the coroutine the borrow runs in. `init()` remains for explicit
pre-warming and is idempotent: a second call, explicit or self-triggered, is a no-op.

```php
use PHPdot\Pool\Pool;
use PHPdot\Pool\PoolConfig;

$pool = new Pool(new RedisConnector(), new PoolConfig(minConnections: 4, maxConnections: 20));
$redis = $pool->borrow();        // initialises, then borrows
```

### Borrow and Release

Borrow a connection, use it, then return it. On exhaustion `borrow()` waits up to
`borrowTimeout`, growing the pool on demand up to `maxConnections`.

```php
$redis = $pool->borrow();       // object, or throws BorrowTimeoutException / PoolClosedException

try {
    $redis->set('key', 'value');
} finally {
    $pool->release($redis);     // return for reuse; double release is ignored
}
```

- `borrow(): object` — throws `PHPdot\Pool\Exception\BorrowTimeoutException` when none becomes
  available within `borrowTimeout`, or `PHPdot\Pool\Exception\PoolClosedException` after `close()`.
- `release(object $connection): void` — returns the connection to the pool; releasing an unknown
  or already-released connection is silently ignored. Every returned connection is cleaned with
  the connector's `reset()` first, always, whatever `validateOnReturn` says: one that cannot be
  cleaned is closed and the pool refilled. Only then, when `validateOnReturn` is `true`, is it
  checked with `isAlive()`. A pool that is closed or draining closes the returned connection
  instead, without cleaning it.

When a wait runs out, the exception's message says why the pool was empty: the pool's name, the
worker, and for every connection who has it, since when, what else that one holds or waits for in the
worker's other pools, and the call it is stopped in. Two pools that wait for each other show there,
where from either one they look like load:

```text
No connection available within 3.0s (pool 'database.main': 10/10, waiting: 3, worker 4127). Its
connections: 1) socket live.as_of (coroutine 578) holds it (3.02s), waits for 'redis.default' (2.99s),
in Swoole\Coroutine\Channel::pop at Pool.php:256; 2) ... Waiting for it while they hold another: 1) POST
/members (coroutine 596) waits for it (3.02s), holds 'redis.default' (3.02s), ...
```

The registry names each pool and asks the container's `CurrentWorkInterface` (phpdot/logs binds it) for
the request or message a coroutine runs. A `Pool` made by hand takes its name, and the `Holdings` it
shares with others, as its third and fourth arguments.

### Long waits

Whoever has waited `warnAfter` seconds (0.25 by default, `0.0` never) is told of while the wait still lasts: who holds
every connection at that moment, since when and where each stands. After the wait, the holders would be others.

A pool of the registry writes it through the container's tracer as `pool.waited_long`, on the channel `pool`, with the
pool, the server and worker, how many wait, and the picture. A pool made by hand takes a closure as its fifth
argument and gives it a `LongWait`.

One picture a second at most for each pool and worker; `crossed` says how many passed the line within that second. The
line is written when that second is over, and `at` says when its picture was taken. The wait itself is never
interrupted: a timer beside it takes the picture, so nobody loses their place in the line. A wait that is short writes
nothing and costs that one timer.

### Discard

Permanently close a connection that must not be reused (a broken one), freeing its slot.

```php
$pool->discard($redis);         // close + free the slot, never re-pool
```

### Configuration

`PoolConfig` is an immutable value object (also discoverable as `#[Config('pool')]`).

```php
use PHPdot\Pool\PoolConfig;

new PoolConfig(
    minConnections: 2,                  // pre-created on init; pool never shrinks below this
    maxConnections: 10,                 // hard cap per worker
    borrowTimeout: 3.0,                 // seconds to wait when exhausted
    maxIdleTime: 300.0,                 // seconds before an idle connection is reaped (0.0 = off)
    idleCheckInterval: 30.0,            // seconds between idle-cleanup runs
    heartbeatInterval: 0.0,             // seconds between heartbeats (0.0 = off)
    validateOnBorrowAfterIdle: 5.0,     // isAlive() on borrow after N idle secs; 0.0 = always; <0 = off
    validateOnReturn: true,             // isAlive() on release, after the reset() every release runs
    maxLifetime: 1800.0,                // seconds a connection lives before it is replaced (0.0 = never)
    warnAfter: 0.25,                    // seconds a wait lasts before it is told (0.0 = never)
);
```

Total connections to the backing service = workers x `maxConnections` (e.g. 4 x 10 = 40).

### Idle Cleanup

When `maxIdleTime > 0.0`, a timer every `idleCheckInterval` seconds closes connections idle
longer than `maxIdleTime`, never dropping below `minConnections`. Connections in use are untouched.

### Lifetime

A connection is replaced once it is `maxLifetime` seconds old (1800, half an hour, by default; `0.0`
never). Its age counts from when it was opened. A connection that old is closed instead of put back
when it is released, and closed by the idle check while it waits in the pool, even at
`minConnections`; the pool opens a new one to keep its minimum. It is never retired while borrowed:
the request holding it finishes with it. So a server's own limits (a load balancer's connection
time, a failover to a new primary, memory a backend session keeps growing) never meet a connection
kept for days. The idle check runs when `idleCheckInterval > 0.0` and either `maxIdleTime` or
`maxLifetime` is set.

### Heartbeat

When `heartbeatInterval > 0.0`, a separate timer calls `isAlive()` on idle connections and closes
dead ones, refilling toward `minConnections`. Off by default — enable it for backends that drop
idle connections aggressively.

### Validate on Borrow and Return

- **On borrow** — when `validateOnBorrowAfterIdle >= 0.0` and a popped connection has been idle at
  least that many seconds, `isAlive()` is called before hand-off; a dead one is closed and the
  borrow loop tries again. `0.0` validates every borrow; a negative value disables it.
- **On return** — when `validateOnReturn` is `true` (default), `release()` calls `isAlive()` after
  cleaning the connection and discards (rather than re-pools) dead connections, so a connection
  poisoned mid-use cannot be handed straight back out. Turning it off skips only this check: the
  cleaning with `reset()` runs on every release regardless.

### Stats

`stats()` returns an immutable `PoolStats` snapshot for monitoring and health checks.

```php
$s = $pool->stats();
$s->active; $s->idle; $s->total;                     // live counts
$s->borrowCount; $s->releaseCount; $s->discardCount; // lifetime counters
$s->createCount; $s->closeCount; $s->timeoutCount; $s->waitingCount;
```

`takeLongestWait()` gives the longest anybody waited since it was last asked, and `PoolRegistry::numbers()` the
numbers of every pool by name. `Bridge\PoolStart` gives them to the server's round of numbers.

### Shutdown and Draining

- `close(): void` — full synchronous shutdown: stop timers, drain and close idle connections;
  borrowed connections close on their later release. `isClosed(): bool` reports the state.
- `suspendTimers(): void` — stop the idle/heartbeat timers **without** closing the pool, so
  in-flight `borrow()` calls still complete against live connections. Use it on `onWorkerExit`
  during a graceful drain; the OS closes pooled connections when the worker exits.
- `drain(): void` — the worker-exit call: stop the timers and stop validating, so nothing parks
  the exiting worker. `PoolRegistry::drainAll()` does it for every pool it built.

With `phpdot/server`, nothing has to be written. `PoolRegistry` is a `#[Singleton]`: one registry,
and so one set of pools, for the whole life of a worker. `Bridge\PoolStart` (a `#[ServerListener]`
of `WorkerStarted`) builds it as the worker starts, and `Bridge\PoolDrain` (of `WorkerExiting`)
calls `PoolRegistry::drainAll()` as it exits; a pool first built after the drain starts drained.
phpdot/package finds both when it builds the definitions and the server subscribes them. Without
the drain, a pool's timers hold an exiting worker's event loop until the server's shutdown window
runs out.

### Framework Wiring — the DI way

Applications do not touch `Pool` at all. `pooled()` binds a connection class to a named pool
as a **scoped definition**: the first resolution inside a coroutine borrows from the pool,
every later resolution in the same coroutine returns the same connection, and coroutine end
releases it — the container's own scoping does the lifecycle. Outside a coroutine (CLI, boot,
migrations) the same definition hands a dedicated, unpooled connection.

```php
use function PHPdot\Pool\pooled;

$builder->add(RedisConnection::class, pooled('redis', RedisConnector::class));
$builder->add('redis.cache',         pooled('redis.cache', RedisConnector::class));
```

Each pool reads its own client's config block: the `pool` key sizes the pool, everything
else in the block hydrates the connector's configuration — when that parameter is a concrete
class (`RedisConnector(RedisConfig)`), automatically; when it is an interface, bind the
interface and the registry resolves it from the container. Dotted names address a multi-pool
client's `pools` sub-block.

```php
// config/redis.php
return [
    'host' => env('REDIS_HOST'),
    'pool' => ['min' => 5, 'max' => 100],
];

// config/pool.php: the defaults every pool starts from; a pool's own `pool` key overrides one
return [
    'validateOnReturn' => false,
    'maxLifetime' => 1800,
];

// config/redis.php, several pools
return [
    'pools' => [
        'cache'   => ['host' => env('REDIS_CACHE_HOST'),   'pool' => ['max' => 20]],
        'session' => ['host' => env('REDIS_SESSION_HOST'), 'pool' => ['max' => 5]],
    ],
];
```

A client whose connections do not sit in a `pools` sub-block — a database with
`connections.<name>`, each a different driver — builds its connectors itself: it passes a
`ConnectorFactory` instead of a connector class, carrying the connection's own block (its `pool`
key sizes the pool, as anywhere else) and the closure that builds the connector from the rest of
the block. The closure also receives the container, for what the connector needs beside its block
(the tracer). The registry then reads no config section for that name.

```php
use PHPdot\Pool\ConnectorFactory;
use function PHPdot\Pool\pooled;

$block = ['driver' => 'pgsql', 'database' => 'reports', 'pool' => ['max' => 20]];

$builder->add('db.reports', pooled('database.reports', new ConnectorFactory(
    $block,
    static fn(array $block): DatabaseConnector => $factory->connector('reports', $block),
)));
```

**Sizing model:** a scoped connection is held for the whole request, so a pool's `max` must
cover that worker's concurrent requests — a database pool of 100 is that model, and a
non-hookable client like MongoDB (`'pool' => ['max' => 1]`) serialises through a single
connection. Long-lived coroutines (SSE, WebSocket streams) must not hold a scoped connection
for the stream's lifetime: resolve them through `PoolRegistry::connection()` and release
when the work, not the stream, ends.

The worker-exit drain is the package's own (`Bridge\PoolDrain`, above): an application writes
nothing for it.

For direct, manual wiring the low-level hooks remain: construct the pool after the worker
fork, `suspendTimers()` on worker exit, `close()` on worker stop.

## Architecture

```mermaid
graph TD
    CALLER["Caller coroutine<br/><br/>borrow() → use → release()"]

    subgraph Pool
        direction TB
        CHAN["Coroutine Channel of PooledItem<br/><br/>Coroutine-safe bounded FIFO.<br/>pop() suspends only the caller,<br/>push() wakes the next waiter"]
        GROW["On-demand growth<br/><br/>reserve the slot before connect(),<br/>capped at maxConnections"]
        CLEAN["Cleaning<br/><br/>reset() on every return,<br/>before any validation"]
        VALID["Validation<br/><br/>isAlive() on borrow-after-idle<br/>and on return"]
        TIMERS["Timers<br/><br/>idle cleanup + optional heartbeat"]
    end

    CONN["ConnectorInterface<br/><br/>from phpdot/contracts:<br/>connect / isAlive / reset / close"]
    CFG["PoolConfig<br/><br/>Config('pool') — sizing, timeouts,<br/>idle cleanup, heartbeat, validation"]
    STATS["PoolStats<br/><br/>Immutable monitoring snapshot"]

    CALLER --> Pool
    CFG --> Pool
    Pool --> CONN
    Pool --> STATS
```

`Pool` is built on `Swoole\Coroutine\Channel`, a coroutine-safe bounded FIFO: `pop()` suspends
only the calling coroutine (never the worker process), `push()` wakes the next waiter, and the
lock is at the C level. Growth reserves the slot (`currentCount++`) before the yielding
`connect()`, so concurrent coroutines cannot overshoot `maxConnections`. The connection type is
supplied entirely through `ConnectorInterface`, which lives in `phpdot/contracts` — this package
depends on the contract, never on a concrete driver.

## Testing

The package is standalone-testable:

```bash
composer install
composer test        # PHPUnit
composer analyse     # PHPStan, level max + strict rules
composer cs-check    # PHP-CS-Fixer
composer check       # all three
```

## License

MIT.

**This repository is a read-only mirror**, generated by CI from
[phpdot/monorepo](https://github.com/phpdot/monorepo). [Pull requests](https://github.com/phpdot/monorepo/pulls)
and [issues](https://github.com/phpdot/monorepo/issues) belong in the monorepo.
