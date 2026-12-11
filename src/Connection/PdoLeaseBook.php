<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Connection;

use PDO;
use Waffle\Commons\Contracts\Service\ResettableInterface;

use function array_fill_keys;
use function array_keys;
use function count;
use function spl_object_id;

/**
 * The {@see PDOConnectionPool}'s handle bookkeeping, keyed by `spl_object_id()`
 * so a handle is tracked by identity and can never be double-counted or
 * double-pooled: the idle handles, the borrowed ones, and the set this pool has
 * issued and not yet discarded (DBAL-03), which rejects a lease that did not
 * originate here so a foreign handle is never pooled.
 *
 * @internal A collaborator of {@see PDOConnectionPool}; not part of the
 *           component's public API.
 */
final class PdoLeaseBook implements ResettableInterface
{
    /** @var array<int, PDO> */
    private array $idle = [];

    /** @var array<int, PDO> */
    private array $inUse = [];

    /** @var array<int, true> */
    private array $issued = [];

    /**
     * Remove idle handles in order until one proves alive, and return it, or
     * null when none does. A dead handle leaves with its issued mark and the
     * statements bound to it (the liveness forgets its proof itself).
     */
    public function takeLive(ConnectionLiveness $liveness, PreparedStatementCache $statements): ?PDO
    {
        foreach ($this->idle as $id => $connection) {
            unset($this->idle[$id]);
            if ($liveness->isLive($id, $connection)) {
                return $connection;
            }

            unset($this->issued[$id]);
            $statements->forget($id);
        }

        return null;
    }

    /** Record the handle as borrowed and issued by this pool; return its id. */
    public function lend(PDO $connection): int
    {
        $id = spl_object_id($connection);
        $this->inUse[$id] = $connection;
        $this->issued[$id] = true;

        return $id;
    }

    /**
     * Return a borrowed handle to the idle set and give its id, or null when
     * this pool never issued it (DBAL-03). Re-keyed on the object id, so giving
     * the same handle back twice is a no-op rather than a duplicate idle entry.
     */
    public function giveBack(PDO $connection): ?int
    {
        $id = spl_object_id($connection);
        if (($this->issued[$id] ?? false) === false) {
            return null;
        }

        unset($this->inUse[$id]);
        $this->idle[$id] = $connection;

        return $id;
    }

    /**
     * End of a worker iteration: every borrowed handle returns to the idle set,
     * and the issued set becomes exactly the warm idle handles. They survive the
     * request and stay ours to reclaim (DBAL-03), while any discarded handle's
     * mark is dropped, so the set never grows unbounded.
     */
    #[\Override]
    public function reset(): void
    {
        foreach ($this->inUse as $id => $connection) {
            $this->idle[$id] = $connection;
        }
        $this->inUse = [];
        $this->issued = array_fill_keys(array_keys($this->idle), true);
    }

    /** @return array<int, PDO> */
    public function idle(): array
    {
        return $this->idle;
    }

    public function idleCount(): int
    {
        return count($this->idle);
    }

    public function activeCount(): int
    {
        return count($this->inUse);
    }
}
