<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Connection;

use PDO;
use PDOException;
use Waffle\Commons\Contracts\Service\ResettableInterface;

use function array_intersect_key;
use function microtime;
use function spl_object_id;

/**
 * The {@see PDOConnectionPool}'s proof-of-life bookkeeping ([CARRY-01]): when each
 * connection was last proven alive (created, or answered the ping), and the
 * ping itself. Only "proven" counts: a connection coming back from a lease may
 * be one the request found dead, and the pool never sees the caller's errors.
 *
 * @internal A collaborator of {@see PDOConnectionPool}; not part of the component's
 *           public API.
 */
final class ConnectionLiveness implements ResettableInterface
{
    /**
     * Connection id → `microtime(true)` of its last proof of life.
     *
     * @var array<int, float>
     */
    private array $verifiedAt = [];

    /**
     * @param non-empty-string $pingQuery       Liveness probe.
     * @param int              $pingFreshnessMs Window in which a proof stays valid; 0 pings every time.
     */
    public function __construct(
        private readonly string $pingQuery,
        private readonly int $pingFreshnessMs,
    ) {}

    /**
     * Whether the connection may be dispensed: proven alive inside the window,
     * or answering the ping now (which renews its proof). A connection that
     * fails the ping loses its proof. So does one still inside a transaction,
     * whatever its proof: a lease starts outside one, and the pool's reset has
     * already tried the rollback, so it failed, as it does on a connection the
     * database dropped mid-transaction. Dispensed inside the window, that
     * connection would fail the next request on `beginTransaction()`. The check
     * reads the driver's own state, without a round trip.
     */
    public function isLive(int $id, PDO $connection): bool
    {
        if (!$connection->inTransaction() && ($this->isFresh($id) || $this->verify($id, $connection))) {
            return true;
        }

        $this->forget($id);

        return false;
    }

    /** Record a proof of life now (connecting proves it, as a ping would). */
    public function prove(int $id): void
    {
        $this->verifiedAt[$id] = microtime(true);
    }

    /**
     * Record a proof of life for a connection just opened (connecting proves it
     * alive, as a ping would), and return it.
     */
    public function proven(PDO $connection): PDO
    {
        $this->prove(spl_object_id($connection));

        return $connection;
    }

    public function forget(int $id): void
    {
        unset($this->verifiedAt[$id]);
    }

    /**
     * Keep only the proofs of the given connections (the warm idle set that
     * survives a request); nothing else keeps one.
     *
     * @param array<int, PDO> $connections
     */
    public function retain(array $connections): void
    {
        $this->verifiedAt = array_intersect_key($this->verifiedAt, $connections);
    }

    #[\Override]
    public function reset(): void
    {
        $this->verifiedAt = [];
    }

    /**
     * True when the connection was proven alive less than `$pingFreshnessMs` ago,
     * so it may leave without the probe. A clock that moved backwards makes the
     * proof stale, never fresh.
     */
    private function isFresh(int $id): bool
    {
        $verifiedAt = $this->verifiedAt[$id] ?? null;
        if ($this->pingFreshnessMs === 0 || $verifiedAt === null) {
            return false;
        }

        $elapsedMs = (microtime(true) - $verifiedAt) * 1000;

        return $elapsedMs >= 0 && $elapsedMs < $this->pingFreshnessMs;
    }

    /**
     * Lightweight liveness probe: a connection that cannot answer the ping query
     * is dead and will be recycled by the pool; one that answers is proven alive
     * as of now.
     */
    private function verify(int $id, PDO $connection): bool
    {
        try {
            $statement = $connection->query($this->pingQuery);
            if ($statement !== false) {
                // Free the probe's result buffer immediately.
                $statement->closeCursor();
            }
        } catch (PDOException) {
            return false;
        }

        $this->prove($id);

        return true;
    }
}
