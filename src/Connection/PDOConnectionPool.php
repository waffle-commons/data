<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Connection;

use Closure;
use PDO;
use PDOStatement;
use Waffle\Commons\Contracts\Data\Connection\ConnectionInterface;
use Waffle\Commons\Contracts\Data\Connection\ConnectionKind;
use Waffle\Commons\Contracts\Data\Connection\ConnectionTrackerInterface;
use Waffle\Commons\Contracts\Data\Connection\PdoConnectionInterface;
use Waffle\Commons\Contracts\Data\Connection\RelationalConnectionPoolInterface;
use Waffle\Commons\Contracts\Service\ResettableInterface;
use Waffle\Commons\Data\Exception\DatabaseException;

use function spl_object_id;

/**
 * Stateless, worker-safe pool of reusable PDO connections.
 *
 * Built for FrankenPHP resident-worker mode: a bounded set of connections is
 * kept warm across requests rather than opened and torn down per request. Two
 * guarantees make that safe:
 *
 *  - **Ping-before-dispense** — every connection is probed with a lightweight
 *    `SELECT 1` before it leaves the pool; a connection whose socket has dropped
 *    is discarded and transparently replaced, so a stale handle never reaches
 *    the caller. With a freshness window ([CARRY-01]) a connection proven alive
 *    less than `$pingFreshnessMs` ago leaves without the probe; an older one is
 *    still probed.
 *  - **Reset between requests** — {@see self::reset()} rolls back any dangling
 *    transaction, returns borrowed handles to the idle set, clears the
 *    prepared-statement cache, and drops any request-scoped affinity, leaving no
 *    per-request state to leak into the next iteration.
 *
 * For the failsafe transaction middleware (DBAL-01) the pool also supports a
 * request-scoped affinity ({@see self::beginRequestScope()} / {@see self::endRequestScope()}):
 * while a scope is open every {@see self::acquire()} returns the SAME pinned lease
 * and {@see self::release()} of it is a no-op, so the middleware's single
 * transaction contains every downstream repository write.
 *
 * All internal maps are keyed by `spl_object_id()` so a connection is tracked by
 * identity and can never be double-counted or double-pooled.
 */
final class PDOConnectionPool implements RelationalConnectionPoolInterface, ResettableInterface
{
    /**
     * Kind-scoped prefix of a connection's DIAG-03 trace id, so the ledger never
     * confuses a recycled `spl_object_id()` with a handle of another kind.
     */
    private const string TRACE_PREFIX = 'pdo:';

    /** The idle, borrowed and issued handles (DBAL-03). */
    private readonly PdoLeaseBook $leases;

    /** Per-connection prepared-statement cache, cleared on {@see self::reset()}. */
    private readonly PreparedStatementCache $statements;

    /** When each connection was last proven alive, and the ping ([CARRY-01]). */
    private readonly ConnectionLiveness $liveness;

    /** Opens handles under the ceiling and rolls back what a request left open. */
    private readonly PdoHandleFactory $handles;

    /**
     * Request-scoped pinned lease (DBAL-01). While set, {@see self::acquire()}
     * returns this same lease and {@see self::release()} of it is a no-op, so the
     * failsafe transaction middleware can open ONE transaction that every
     * downstream repository write runs inside.
     */
    private ?PdoConnection $pinnedLease = null;

    /**
     * @param Closure(): PDO $factory        Produces a freshly connected PDO. The pool
     *                                        re-enforces exception error-mode on every
     *                                        connection it creates.
     * @param int            $maxConnections Hard ceiling on simultaneously borrowed
     *                                        connections; protects the worker from
     *                                        unbounded socket growth.
     * @param non-empty-string $pingQuery     Liveness probe executed before dispensing.
     * @param ?ConnectionTrackerInterface $tracker DIAG-03 orphaned-connection tracer.
     *                                        Null (the default) disables tracing entirely —
     *                                        zero overhead in production; a dev wiring injects
     *                                        a tracker so a borrowed-but-never-released handle
     *                                        is surfaced at request end.
     * @param int $pingFreshnessMs            How long, in milliseconds, a connection proven
     *                                        alive (created, or answered the ping) is dispensed
     *                                        again without a new ping ([CARRY-01]). 0, the
     *                                        default, pings on every dispense. The trade-off: a
     *                                        connection the database dropped can fail requests
     *                                        for up to this long after it was last proven alive;
     *                                        an older one is pinged and, if dead, replaced. One
     *                                        left inside a transaction its rollback could not end
     *                                        is never dispensed again, inside the window or not.
     *
     * @throws DatabaseException When $maxConnections is below 1 or $pingFreshnessMs is negative.
     */
    public function __construct(
        Closure $factory,
        int $maxConnections = 8,
        private readonly string $pingQuery = 'SELECT 1',
        private readonly ?ConnectionTrackerInterface $tracker = null,
        int $pingFreshnessMs = 0,
    ) {
        if ($maxConnections < 1) {
            throw new DatabaseException('A connection pool must allow at least one connection.');
        }

        if ($pingFreshnessMs < 0) {
            throw new DatabaseException('The ping freshness window cannot be negative.');
        }

        $this->leases = new PdoLeaseBook();
        $this->statements = new PreparedStatementCache();
        $this->liveness = new ConnectionLiveness($pingQuery, $pingFreshnessMs);
        $this->handles = new PdoHandleFactory($factory, $maxConnections);
    }

    /**
     * Borrow a healthy relational connection lease (ping-before-dispense).
     *
     * While a request scope is open ({@see self::beginRequestScope()}) every call
     * returns the SAME pinned lease, so all repository work in the request shares
     * one connection.
     *
     * @throws DatabaseException When no healthy connection can be dispensed.
     */
    #[\Override]
    public function acquire(): PdoConnectionInterface
    {
        if ($this->pinnedLease !== null) {
            return $this->pinnedLease;
        }

        return new PdoConnection($this->acquireRaw(), $this->pingQuery);
    }

    /**
     * Open a request-scoped connection affinity and return the pinned lease
     * (DBAL-01). Idempotent within a scope: a nested call returns the
     * already-pinned lease.
     *
     * @throws DatabaseException When no healthy connection can be dispensed.
     */
    #[\Override]
    public function beginRequestScope(): PdoConnectionInterface
    {
        if ($this->pinnedLease !== null) {
            return $this->pinnedLease;
        }

        $lease = new PdoConnection($this->acquireRaw(), $this->pingQuery);
        $this->pinnedLease = $lease;

        return $lease;
    }

    /**
     * Close the request-scoped affinity and actually return the pinned
     * connection to the idle set (DBAL-01). No-op when no scope is open.
     */
    #[\Override]
    public function endRequestScope(): void
    {
        $lease = $this->pinnedLease;
        if ($lease === null) {
            return;
        }

        // Unpin first so the now-unprotected release reclaims the handle.
        $this->pinnedLease = null;
        $this->release($lease);
    }

    #[\Override]
    public function release(ConnectionInterface $connection): void
    {
        // Fail-soft: a lease minted by another pool (or another backend kind) is
        // not ours to reclaim — silently ignore it. And while the scope owns the
        // pinned lease, releasing it is a no-op so a downstream repository cannot
        // return the middleware's transaction connection to the idle set mid-request.
        if (!$connection instanceof PdoConnectionInterface || $connection === $this->pinnedLease) {
            return;
        }

        // DBAL-03: a lease whose handle this pool never issued is not ours.
        $id = $this->leases->giveBack($connection->pdo());
        if ($id !== null) {
            $this->tracker?->trackClose(self::TRACE_PREFIX . $id);
        }
    }

    /**
     * Find or establish a healthy raw PDO handle, registering it as in-use. An
     * idle handle that fails its probe is dropped with any statements bound to
     * it, and the next idle handle (or a fresh one) is tried.
     *
     * @throws DatabaseException When no healthy connection can be dispensed.
     */
    private function acquireRaw(): PDO
    {
        $connection = $this->leases->takeLive($this->liveness, $this->statements) ?? $this->liveness->proven(
            $this->handles->open($this->leases->activeCount()),
        );
        $id = $this->leases->lend($connection);
        $this->tracker?->trackOpen(self::TRACE_PREFIX . $id, ConnectionKind::Pdo);

        return $connection;
    }

    /**
     * Borrow-and-cache a prepared statement for the given connection.
     *
     * Repeated calls with the same SQL on the same connection return the same
     * compiled handle, sparing the round-trip; the cache is wiped on
     * {@see self::reset()} so it never crosses a request boundary.
     *
     * @throws DatabaseException When the statement cannot be prepared.
     */
    public function prepare(PdoConnectionInterface $connection, string $sql): PDOStatement
    {
        return $this->statements->prepare($connection->pdo(), $sql);
    }

    /**
     * Release request-scoped state at the end of a worker iteration.
     *
     * Borrowed handles return to the idle set, any open transaction is rolled
     * back (a request that crashed mid-transaction must never leak a lock into
     * the next one), and the statement cache is cleared. The underlying sockets
     * stay open so the next request reuses warm connections.
     */
    #[\Override]
    public function reset(): void
    {
        // Drop any request-scoped affinity: its underlying PDO is already in
        // $inUse and is rolled back + recycled by the idle path below.
        $this->pinnedLease = null;

        // Borrowed handles return to the idle set, which becomes the issued set.
        $this->leases->reset();
        foreach ($this->leases->idle() as $connection) {
            $this->handles->rollBackDangling($connection);
        }

        $this->statements->reset();
        // The warm handles keep their proof of life across requests; nothing else does.
        $this->liveness->retain($this->leases->idle());
    }

    /** Number of warm, idle connections currently held. */
    public function idleCount(): int
    {
        return $this->leases->idleCount();
    }

    /** Number of connections currently borrowed by callers. */
    public function activeCount(): int
    {
        return $this->leases->activeCount();
    }
}
