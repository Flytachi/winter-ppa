<?php

declare(strict_types=1);

namespace Flytachi\Winter\Ppa\Pool;

use Flytachi\Winter\Cdo\Config\Common\DbConfigInterface;
use Flytachi\Winter\Cdo\Connection\CDO;
use Flytachi\Winter\Base\Runtime;
use Flytachi\Winter\CPool\ConnectionPool;
use Flytachi\Winter\CPool\PoolEntry;
use Flytachi\Winter\CPool\PoolException;
use Flytachi\Winter\CPool\PoolPolicy;
use Flytachi\Winter\CPool\SingleConnection;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * PpaConnectionPool — driver-agnostic connection pool for FPM and Swoole.
 *
 * ## FPM (no coroutines)
 * Behaves identically to the original CDO `ConnectionPool`:
 * one `CDO` instance per config class per process, reused for the entire request.
 *
 * ## Swoole (coroutines)
 * Uses the framework's {@see ConnectionPool} (a HikariCP-inspired pool over a
 * `Swoole\Coroutine\Channel`) per config class. Connections are created **lazily** —
 * only when first requested, up to `poolMaxConnections`. On the **first** `db()` call
 * inside a coroutine one connection is borrowed and cached in the coroutine context;
 * a `defer` returns it automatically when the coroutine ends — no manual release
 * anywhere in the codebase.
 *
 * Unlike a plain `Swoole\ConnectionPool` (a dumb channel), {@see ConnectionPool}
 * actively keeps connections usable across a database outage: a connection idle beyond
 * `aliveBypassWindow` is probed on borrow ({@see CdoConnectionFactory::validate()} →
 * `ping()`) and a dead one is retired for a fresh socket, and a connection older than
 * `maxLifetime` is rotated before it can go stale — restoring the FPM-era resilience
 * (fresh connection ⇒ self-heal after recovery) without a per-borrow probe on hot
 * connections.
 *
 * ## Pool size
 * Configs that implement {@see PpaPoolConfigInterface} (via {@see PpaPoolTrait})
 * control `poolMaxConnections` and `poolWaitTimeout`.
 * Configs that do NOT implement the interface default to {@see DEFAULT_POOL_SIZE}
 * connections (Swoole only — FPM uses a single {@see $static} CDO and never
 * touches the pool). The default is a modest middle ground: it unblocks
 * coroutine concurrency without letting `worker_num × poolMax × instances`
 * exhaust the database connection limit. Deployments with high concurrency
 * should implement {@see PpaPoolConfigInterface} and tune the size against
 * their database `max_connections`.
 *
 * ## Works with every CDO driver
 * The pool operates on `CDO` objects produced by `DbConfigInterface::connection()`,
 * so it is driver-agnostic — pgsql, mysql, oci, sqlite — anything CDO supports.
 *
 * @link https://winterframe.net/docs/ppa-pooling Connection pool
 */
final class PpaConnectionPool
{
    /**
     * Default Swoole pool size for configs that don't implement PpaPoolConfigInterface.
     * Modest by design: keeps `worker_num × poolMax × instances` within typical
     * database connection limits while still allowing coroutine concurrency.
     */
    private const int DEFAULT_POOL_SIZE = 5;

    /**
     * Swoole: one ConnectionPool per config class.
     * @var array<string, ConnectionPool>
     */
    private static array $pools = [];

    /**
     * Config instances — shared across FPM and Swoole modes.
     * @var array<string, DbConfigInterface>
     */
    private static array $configs = [];

    /**
     * FPM / non-coroutine: one self-maintaining {@see SingleConnection} per config
     * class for the lifetime of the process.
     * @var array<string, SingleConnection>
     */
    private static array $static = [];

    /**
     * Timezone last applied to each pooled connection, so {@see syncTimezone()} can skip
     * a `SET TIMEZONE` the connection does not need.
     *
     * Keyed by the pooled resource itself — {@see CdoConnectionFactory} pools the config
     * instance — and weak, so the entry disappears with the connection instead of
     * pinning a closed one in memory.
     *
     * Built lazily — `new WeakMap()` is not a constant expression, so it cannot be a
     * property default.
     *
     * @var \WeakMap<object, string>|null
     */
    private static ?\WeakMap $appliedTimezone = null;

    private static ?LoggerInterface $logger = null;

    /**
     * Where the session timezone of a pooled connection comes from.
     *
     * Unset — and by default it is — no `SET TIMEZONE` is ever sent, which is the only
     * honest default for a library: imposing a zone on someone's database session is a
     * policy decision, and the pool does not know the policy.
     *
     * @var (callable(): string)|null
     */
    private static $timezoneProvider = null;

    /**
     * Installs the provider. It is called on **every** `db()` call, so it must be cheap
     * and it must be per unit of work — a coroutine-local value, not a process global.
     *
     * @param (callable(): string)|null $provider `null` switches the synchronisation off.
     */
    public static function setTimezoneProvider(?callable $provider): void
    {
        self::$timezoneProvider = $provider;
        self::$appliedTimezone  = null;
    }

    /**
     * Where pool events go. Until a logger is installed the pool is silent.
     *
     * It is injected rather than fetched from a factory: a library that insists on a
     * particular logging setup being initialised first cannot be used outside the
     * framework that initialises it — and the pool is useful on its own.
     */
    public static function setLogger(LoggerInterface $logger): void
    {
        self::$logger = $logger;
    }

    private static function logger(): LoggerInterface
    {
        return self::$logger ??= new NullLogger();
    }

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Returns the initialised config for the given class.
     *
     * Instantiates and calls `setUp()` on first access; returns the cached
     * instance on subsequent calls.  Replaces `ConnectionPool::getConfigDb()`.
     */
    public static function getConfigDb(string $configClass): DbConfigInterface
    {
        $key = base64_encode($configClass);
        if (!isset(self::$configs[$key])) {
            /** @var DbConfigInterface $config */
            $config = new $configClass();
            $config->setLogger(self::logger());
            $config->setUp();
            // setUp() may yield (it reads the environment, a file): another coroutine may
            // have registered the config meanwhile, and that one stays — every caller
            // must share one config object.
            if (!isset(self::$configs[$key])) {
                self::$configs[$key] = $config;
                self::logger()->debug("config registered: {$configClass} driver={$config->getDriver()}");
            }
        }
        return self::$configs[$key];
    }

    /**
     * Returns an active CDO connection for the given config class.
     *
     * - **FPM**: process-level singleton CDO (identical to original behaviour).
     * - **Swoole**: borrows one CDO from {@see \Swoole\ConnectionPool} on the
     *   first call per coroutine, caches it in coroutine context, and registers
     *   a `defer` to return it automatically when the coroutine ends.
     *
     * Replaces `ConnectionPool::db()`.
     *
     * @throws PpaPoolException When the pool is exhausted within the configured timeout.
     */
    public static function db(string $configClass): CDO
    {
        if (!Runtime::isSwooleCoroutine()) {
            return self::staticDb($configClass);
        }

        return self::coroutineDb($configClass);
    }

    /**
     * Returns all currently registered config instances (diagnostics). The kernel's health
     * check does not use it: it builds config instances of its own.
     *
     * @return DbConfigInterface[]
     */
    public static function showDbConfigs(): array
    {
        return self::$configs;
    }

    /**
     * Reports a failure that happened **while using** a borrowed connection, so a dead
     * one is retired instead of being handed to the next caller.
     *
     * Only a genuine connection loss evicts ({@see ConnectionLoss}) — a constraint
     * violation or a syntax error means the connection is healthy and is left alone.
     *
     * The pool deliberately does **not** retry the failed statement. It cannot know
     * what was executed: the break may have happened after the server applied the
     * write, so replaying it could duplicate the effect, and replaying one statement
     * of an interrupted transaction is meaningless. The request fails once; the
     * connection is thrown away, so the next one — including the next query in this
     * same request — gets a healthy connection.
     *
     * @param class-string $configClass Config whose connection failed.
     * @param Throwable $error The failure as thrown by CDO/PDO.
     * @return bool Whether the connection was classified as lost and evicted.
     */
    public static function reportFailure(string $configClass, Throwable $error): bool
    {
        $lost      = ConnectionLoss::isLost($error);
        $undecided = !$lost && ConnectionLoss::isUndecided($error);
        if (!$lost && !$undecided) {
            return false;
        }

        $key = base64_encode($configClass);

        if (Runtime::isSwooleCoroutine()) {
            $ctxKey = 'ppa_cdo_' . $key;
            $ctx    = \Swoole\Coroutine::getContext();
            $held   = $ctx[$ctxKey] ?? null;
            if (!$held instanceof BorrowedConnection) {
                return false;
            }
            $config = $held->entry->resource;
            if ($undecided && $config instanceof DbConfigInterface && CdoConnectionFactory::probe($config)) {
                return false; // the driver was vague but the connection answered
            }
            // Mark for the defer to evict, and drop it from the context so the next
            // query in this same coroutine borrows a fresh connection.
            $held->dead = true;
            unset($ctx[$ctxKey]);
            self::logger()->warning("evict: {$configClass} (connection lost in use)");

            return true;
        }

        // Static (FPM / non-coroutine) path: close now, reopen lazily on next use.
        if (!isset(self::$static[$key])) {
            return false;
        }
        $config = self::$static[$key]->peek();
        if ($undecided && $config instanceof DbConfigInterface && CdoConnectionFactory::probe($config)) {
            return false;
        }
        self::$static[$key]->evict();
        self::logger()->warning("evict: {$configClass} (connection lost in use)");

        return true;
    }

    /**
     * Gives back, now, every connection this coroutine holds — instead of when the
     * coroutine ends. The next query in it borrows again.
     *
     * A coroutine keeps the connection it first queried on until it finishes. For a
     * request that is right; for a request that goes on long after its last query it
     * is a connection nobody uses: a Server-Sent Events stream whose middleware read
     * the session holds one for as long as the tab is open, and a few open tabs empty
     * the pool for every other request of the worker. Call this when the coroutine is
     * done with the database for a while.
     *
     * A connection inside a transaction is kept, with a warning: given back, it would
     * hand the open transaction to the next borrower — or, reset on return, roll back
     * writes the coroutine still means to commit.
     *
     * Outside a coroutine (FPM, a process without coroutines) it does nothing: there
     * the connection belongs to the process.
     */
    public static function releaseCurrent(): void
    {
        if (!Runtime::isSwooleCoroutine()) {
            return;
        }
        $ctx = \Swoole\Coroutine::getContext();
        $cid = \Swoole\Coroutine::getCid();
        $held = [];
        foreach ($ctx as $key => $value) {
            if (is_string($key) && str_starts_with($key, 'ppa_cdo_') && $value instanceof BorrowedConnection) {
                $held[$key] = $value;
            }
        }
        foreach ($held as $key => $connection) {
            $configClass = (string) base64_decode(substr($key, strlen('ppa_cdo_')), true);
            $config = $connection->entry->resource;
            if ($config instanceof DbConfigInterface && self::inTransaction($config)) {
                self::logger()->warning(
                    "cid={$cid} kept: {$configClass} (a transaction is open — commit or roll it back first)"
                );
                continue;
            }
            unset($ctx[$key]);
            $connection->released = true;
            $pool = self::$pools[base64_encode($configClass)] ?? null;
            if ($pool === null) {
                continue;
            }
            if ($connection->dead) {
                $pool->evict($connection->entry);
                continue;
            }
            self::logger()->debug("cid={$cid} release (early): {$configClass}");
            $pool->release($connection->entry);
        }
    }

    /**
     * Live utilisation of every Swoole coroutine pool, keyed by config FQCN — the
     * HikariCP-style view (active / idle / total vs maximum) for `/actuator/health`.
     *
     * These numbers are **per worker**: each Swoole worker holds its own in-memory
     * pool (as HikariCP is per-JVM), so a health request reflects the worker that
     * served it. The static FPM/non-coroutine path has no pool and is not reported.
     *
     * @return array<string, array{total: int, idle: int, active: int, maximum: int}>
     */
    public static function stats(): array
    {
        $out = [];
        foreach (self::$pools as $key => $pool) {
            $out[base64_decode($key)] = $pool->stats();
        }
        return $out;
    }

    /**
     * Closes every pool and connection this process owns — the worker-shutdown
     * counterpart of {@see reset()}.
     *
     * The difference matters. {@see reset()} is for a **forked child**, which must not
     * close what it inherited — and normally inherits nothing, because the parent ran
     * {@see closeBeforeFork()}. Here the process genuinely owns them, so they are closed
     * properly; just as importantly, closing a pool releases
     * its housekeeping timer, and a live timer would keep the worker's reactor from
     * draining until Swoole force-kills it.
     */
    public static function shutdown(): void
    {
        foreach (self::$pools as $pool) {
            $pool->close();
        }
        foreach (self::$static as $connection) {
            $connection->close();
        }
        self::$pools = [];
        self::$static = [];
        self::$configs = [];
    }

    /**
     * Closes this process's own connections before it forks, so the child inherits
     * nothing — call it in the **parent**, right before `pcntl_fork()`.
     *
     * A fork copies the PDO objects together with their sockets, and there is no way to
     * make a child forget an inherited one quietly: when the child drops the copy — in
     * {@see reset()}, or simply by exiting — the driver tells the server to close the
     * session (Terminate on PostgreSQL, COM_QUIT on MySQL) over the socket it shares with
     * the parent, and the parent's next query fails with "server closed the connection".
     * Closing in the parent first leaves the child nothing to share; both reopen lazily.
     *
     * Covers the non-coroutine connections — the only kind a forking process holds: a
     * Swoole process spawns coroutines, not forks. A persistent connection
     * (`getPersistentStatus()`) is out of its reach: PHP keeps the socket in its own list
     * after the object is gone and hands it to the next `new PDO` with the same DSN — in
     * the child too. Do not combine persistent connections with forking.
     *
     * @throws PpaPoolException When a connection is inside a transaction. Closing it
     *   would roll the transaction back under its owner, and leaving it open would hand
     *   the child the same session; neither is acceptable, so the fork is refused.
     */
    public static function closeBeforeFork(): void
    {
        foreach (self::$static as $connection) {
            $config = $connection->peek();
            // A dead pgsql connection also answers inTransaction() = true once a query on
            // it has failed (its status is "unknown"), so only a connection that still
            // answers counts as a transaction in progress; a dead one is just closed.
            if (
                $config instanceof DbConfigInterface
                && self::inTransaction($config)
                && CdoConnectionFactory::probe($config)
            ) {
                throw new PpaPoolException(
                    'PpaConnectionPool: cannot fork while [' . $config::class . '] has an open transaction'
                    . ' — the child would share its connection. Commit or roll back first.'
                );
            }
        }
        foreach (self::$static as $connection) {
            $connection->close();
        }
    }

    /**
     * Drops every cached connection, pool and config so the next `db()` opens
     * fresh sockets — the fork-safety reset, run in the **child**.
     *
     * A fork copies file descriptors, so any connection cached before the fork
     * would be shared with the parent and corrupt the wire protocol. A forked
     * daemon worker runs this through whatever fork hook its framework provides
     * (the Winter kernel registers one at boot), then re-opens
     * lazily in the child. Because access is static — repositories call
     * `PpaConnectionPool::db()`, never an injected instance — clearing the caches
     * is a complete "reconnect": nothing holds a stale reference.
     *
     * Dropping an inherited PDO object is **not** harmless: its destructor closes the
     * server session the parent is still using. This is only safe because the parent
     * ran {@see closeBeforeFork()} — then there is nothing inherited to drop.
     */
    public static function reset(): void
    {
        // Abandon (never close) each pool first: a housekeeping Timer::tick callback
        // holds a reference to its pool, so a pool that is merely dereferenced would
        // stay alive and keep maintaining connections this process no longer owns.
        // abandon() clears that timer and closes nothing itself.
        foreach (self::$pools as $pool) {
            $pool->abandon();
        }
        self::$pools = [];
        self::$static = [];
        self::$configs = [];

        // The child inherited the parent's publishing identity along with everything
        // else; keeping it would let the child overwrite the parent's telemetry record.
        PoolTelemetry::forget();
    }

    // -------------------------------------------------------------------------
    // Internals
    // -------------------------------------------------------------------------

    /** Whether the connection is mid-transaction; a connection that cannot say is not. */
    private static function inTransaction(DbConfigInterface $config): bool
    {
        try {
            return $config->connection()->inTransaction();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * FPM / non-coroutine path: one {@see SingleConnection} per config class for the
     * process lifetime. For a short FPM request the connection is freshly opened, so
     * the liveness checks are near no-ops; for a long-running non-coroutine process
     * (e.g. a Sync daemon querying the DB) the same idle-gate + maxLifetime that the
     * coroutine pool applies keep the connection healthy across a DB outage.
     */
    private static function staticDb(string $configClass): CDO
    {
        $key = base64_encode($configClass);
        if (!isset(self::$static[$key])) {
            // Register the config for diagnostics (showDbConfigs) and future static knobs.
            self::getConfigDb($configClass);
            self::$static[$key] = new SingleConnection(
                new CdoConnectionFactory($configClass, self::logger()),
                new PoolPolicy(),
            );
            self::logger()->debug("FPM connection opened: {$configClass}");
        }

        /** @var DbConfigInterface $config */
        $config = self::$static[$key]->get();
        return $config->connection();
    }

    /**
     * Swoole path: borrow one connection from the {@see ConnectionPool} on the first
     * call in this coroutine, cache the {@see PoolEntry} in coroutine context, and
     * auto-release via defer when the coroutine ends. The pool validates idle
     * connections and rotates aged ones on borrow (see the class docblock).
     */
    private static function coroutineDb(string $configClass): CDO
    {
        $ctxKey = 'ppa_cdo_' . base64_encode($configClass);
        $ctx    = \Swoole\Coroutine::getContext();

        if (!isset($ctx[$ctxKey])) {
            $pool = self::pool($configClass);
            $cid  = \Swoole\Coroutine::getCid();
            self::logger()->debug("cid={$cid} borrow: {$configClass}");

            try {
                $entry = $pool->borrow();
            } catch (PoolException $e) {
                self::logger()->error("cid={$cid} borrow failed: {$configClass} — {$e->getMessage()}");
                throw new PpaPoolException(
                    "PpaConnectionPool: connection failed for [{$configClass}] — {$e->getMessage()}",
                    previous: $e
                );
            }

            $held = new BorrowedConnection($entry);
            $ctx[$ctxKey] = $held;

            // Auto-return when the coroutine finishes (normal exit OR exception).
            // $held is captured directly — safer than reading from $ctx during teardown —
            // and carries the verdict {@see reportFailure()} may have left on it.
            \Swoole\Coroutine::defer(static function () use ($pool, $held, $cid, $configClass): void {
                if ($held->released) {
                    return;   // given back early, by releaseCurrent()
                }
                if ($held->dead) {
                    self::logger()->warning("cid={$cid} evict: {$configClass} (connection lost in use)");
                    $pool->evict($held->entry);
                    return;
                }
                self::logger()->debug("cid={$cid} release: {$configClass}");
                $pool->release($held->entry);
            });
        }

        /** @var BorrowedConnection $held */
        $held = $ctx[$ctxKey];
        /** @var DbConfigInterface $config */
        $config = $held->entry->resource;
        $cdo    = $config->connection();

        self::syncTimezone($config, $cdo);

        return $cdo;
    }

    /**
     * Makes the connection's session timezone match the request's.
     *
     * This runs on **every** `db()` call, not once per borrow, and that is deliberate:
     * a pooled connection passes from one user to the next, so the previous user's
     * timezone must never be left in place — a client in London would receive dates in
     * Tashkent's zone.
     *
     * Nothing happens unless a provider was installed with {@see setTimezoneProvider()}:
     * a pool has no business deciding what timezone an application means. A framework
     * that tracks the request's zone hands it over here.
     *
     * The provider must be **per unit of work**. Reading PHP's
     * `date_default_timezone_get()` instead — as this once did — means reading an engine
     * global shared by every request in the worker: a request that yields on I/O can
     * resume after a concurrent request has overwritten it, and then hand *that* zone to
     * its own database session. Measured, not theorised.
     *
     * The command itself is skipped when the connection already carries the right zone.
     * That is not the same as hoisting it out of the hot path: the check is per
     * connection, so a connection arriving from a user in another timezone is still
     * corrected, including mid-request. It removes two round-trips per request in the
     * ordinary case where everyone shares one zone.
     */
    private static function syncTimezone(object $config, CDO $cdo): void
    {
        $driver = $cdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if (empty($driver)) {
            return;
        }

        if (self::$timezoneProvider === null) {
            return;
        }

        $applied = self::$appliedTimezone ??= new \WeakMap();
        $tz      = (self::$timezoneProvider)();
        if (($applied[$config] ?? null) === $tz) {
            return;
        }

        $cdo->applyDatabaseTimezone($driver, $tz);
        $applied[$config] = $tz;
    }

    /**
     * Returns (and lazily creates) the {@see ConnectionPool} for the given config class.
     *
     * The {@see CdoConnectionFactory} opens one independent CDO per slot (own socket).
     * The pool is lazy: it opens a connection only when a slot is needed (up to
     * `maximumPoolSize`). Sizing/timeout come from {@see PpaPoolConfigInterface} when
     * the config implements it; `maxLifetime`/`aliveBypassWindow` use the
     * {@see PoolPolicy} defaults.
     */
    private static function pool(string $configClass): ConnectionPool
    {
        $key = base64_encode($configClass);
        if (isset(self::$pools[$key])) {
            return self::$pools[$key];
        }

        // Whatever may yield comes before the pool is registered, never between the check
        // and the registration. Building the config and writing a log record both may
        // (a file write under Swoole's hooks waits on an AIO thread), and while one
        // coroutine waited the others found no pool either: each built its own, only the
        // last stayed registered, and the rest lived on unreachable — with their
        // connections and their housekeeping timers, which shutdown() could not clear,
        // so a stopping worker hung until Swoole killed it at max_wait_time.
        $config = self::getConfigDb($configClass);
        $policy = $config instanceof PpaPoolConfigInterface
            ? new PoolPolicy(
                maximumPoolSize: $config->getPoolMaxConnections(),
                connectionTimeout: $config->getPoolWaitTimeout(),
                keepaliveTime: $config->getKeepaliveTime(),
                idleTimeout: $config->getIdleTimeout(),
                minimumIdle: $config->getMinimumIdle(),
            )
            : new PoolPolicy(maximumPoolSize: self::DEFAULT_POOL_SIZE, connectionTimeout: 3.0);

        // Another coroutine may have registered it while this one waited. A pool that
        // loses the race is only an object: it opens nothing and arms no timer before its
        // first borrow.
        if (isset(self::$pools[$key])) {
            return self::$pools[$key];
        }
        $pool = new ConnectionPool(
            new CdoConnectionFactory($configClass, self::logger()),
            $policy,
        );
        self::$pools[$key] = $pool;

        // First pool in this worker — from here on there is something to report.
        PoolTelemetry::arm();
        self::logger()->debug("pool created: {$configClass} maxConnections={$policy->maximumPoolSize}");

        return $pool;
    }
}
