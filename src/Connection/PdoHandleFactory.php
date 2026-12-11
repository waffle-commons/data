<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Connection;

use Closure;
use PDO;
use PDOException;
use Waffle\Commons\Data\Exception\DatabaseException;

use function sprintf;

/**
 * The {@see PDOConnectionPool}'s handle life cycle: opening a connection under
 * the pool's ceiling (exception error-mode enforced), and rolling back the
 * transaction a request left open. Stateless: the pool owns every handle.
 *
 * @internal A collaborator of {@see PDOConnectionPool}; not part of the
 *           component's public API.
 */
final readonly class PdoHandleFactory
{
    /**
     * @param Closure(): PDO $factory        Produces a freshly connected PDO.
     * @param int            $maxConnections Ceiling on simultaneously borrowed connections.
     */
    public function __construct(
        private Closure $factory,
        private int $maxConnections,
    ) {}

    /**
     * Open a connection, unless `$borrowed` already reaches the ceiling.
     *
     * @throws DatabaseException When the pool is saturated or the factory
     *         cannot establish a connection.
     */
    public function open(int $borrowed): PDO
    {
        if ($borrowed >= $this->maxConnections) {
            throw new DatabaseException(sprintf(
                'Connection pool exhausted: all %d connections are in use.',
                $this->maxConnections,
            ));
        }

        try {
            $connection = ($this->factory)();
            // Force exception error-mode so the liveness probe and every query can
            // rely on thrown PDOExceptions rather than silent boolean failure.
            $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

            return $connection;
        } catch (PDOException $error) {
            throw DatabaseException::fromThrowable($error, 'Failed to establish a database connection.');
        }
    }

    /**
     * Roll back a transaction left open on a handle going back to the idle set.
     */
    public function rollBackDangling(PDO $connection): void
    {
        try {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
        } catch (PDOException) {
            // A dead connection mid-transaction cannot be rolled back. Still
            // inside its transaction, it is culled at its next dispense, inside
            // the ping freshness window too (ConnectionLiveness::isLive()).
        }
    }
}
