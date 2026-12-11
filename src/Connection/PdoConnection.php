<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Connection;

use PDO;
use Throwable;
use Waffle\Commons\Contracts\Data\Connection\PdoConnectionInterface;

/**
 * Request-scoped lease wrapping a pooled {@see PDO} handle.
 *
 * The {@see PDOConnectionPool} mints one of these per {@see PDOConnectionPool::acquire()}
 * so the backend-neutral pool contract can stay free of any `PDO` type while
 * relational repositories still get fully typed access via {@see self::pdo()}.
 *
 * The wrapper is a thin, immutable view over the underlying handle. It carries no identity of
 * its own: the pool tracks the handle itself (D-085, D-086).
 */
final readonly class PdoConnection implements PdoConnectionInterface
{
    /**
     * @param PDO    $pdo       The pooled, exception-error-mode handle.
     * @param string $pingQuery Liveness probe used by {@see self::isAlive()}.
     */
    public function __construct(
        private PDO $pdo,
        private string $pingQuery = 'SELECT 1',
    ) {}

    #[\Override]
    public function pdo(): PDO
    {
        return $this->pdo;
    }

    #[\Override]
    public function isAlive(): bool
    {
        try {
            $statement = $this->pdo->query($this->pingQuery);
            if ($statement !== false) {
                // Free the probe's result buffer immediately.
                $statement->closeCursor();
            }

            return true;
        } catch (Throwable) {
            // The probe never throws (D-084): any failure, a driver error or a closed handle, reads as dead.
            return false;
        }
    }
}
