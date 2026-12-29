<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Repository;

use Generator;
use PDO;
use PDOException;
use PDOStatement;
use Waffle\Commons\Contracts\Data\Connection\RelationalConnectionPoolInterface;
use Waffle\Commons\Data\Compiler\CompiledQuery;
use Waffle\Commons\Data\Compiler\CompiledSave;
use Waffle\Commons\Data\Compiler\CompiledWrite;
use Waffle\Commons\Data\Exception\DatabaseException;
use Waffle\Commons\Data\Hydrator\RowNormaliser;

use function is_bool;
use function is_int;

/**
 * Runs {@see SQLRepository}'s compiled statements on a leased PDO connection:
 * prepare, bind each operand with its explicit driver type, execute, read the
 * rows, and own the transaction of a write unless an outer one is open
 * (DBAL-01). Stateless: it holds no connection and no statement between calls.
 *
 * @internal A collaborator of {@see SQLRepository}; not part of the component's
 *           public API.
 */
final readonly class SQLStatementExecutor
{
    public function __construct(
        private RowNormaliser $normaliser = new RowNormaliser(),
    ) {}

    /**
     * Execute a read and return every row, the cursor closed.
     *
     * @return list<array<string, int|float|string|bool|null>>
     *
     * @throws DatabaseException When the statement fails or a row is not a scalar map.
     */
    public function fetchAll(PDO $connection, CompiledQuery $compiled): array
    {
        $statement = $this->execute($connection, $compiled);

        try {
            $rows = $this->normaliser->normaliseAll($statement->fetchAll(PDO::FETCH_ASSOC));
            $statement->closeCursor();
        } catch (PDOException $error) {
            throw DatabaseException::fromThrowable($error, 'Failed to execute the find query.');
        }

        return $rows;
    }

    /**
     * @throws DatabaseException When the statement cannot be prepared or executed.
     */
    public function execute(PDO $connection, CompiledQuery $compiled): PDOStatement
    {
        try {
            $statement = $connection->prepare($compiled->sql);
            if ($statement === false) {
                throw new DatabaseException('Failed to prepare the compiled query.');
            }

            $this->bind($statement, $compiled->parameters);
            if (!$statement->execute()) {
                throw new DatabaseException('Failed to execute the compiled query.');
            }

            return $statement;
        } catch (PDOException $error) {
            throw DatabaseException::fromThrowable($error, 'Failed to execute the compiled query.');
        }
    }

    /**
     * @return array<string, int|float|string|bool|null>|null
     *
     * @throws DatabaseException When the cursor read fails or yields a non-row.
     */
    public function fetchNext(PDOStatement $statement): ?array
    {
        try {
            return $this->normaliser->fromFetch($statement);
        } catch (PDOException $error) {
            throw DatabaseException::fromThrowable($error, 'Failed to fetch the next row from the cursor.');
        }
    }

    /**
     * @throws DatabaseException When the cursor cannot be closed.
     */
    public function close(PDOStatement $statement): void
    {
        try {
            $statement->closeCursor();
        } catch (PDOException $error) {
            throw DatabaseException::fromThrowable($error, 'Failed to close the cursor.');
        }
    }

    /**
     * Stream a read's rows one at a time from a pooled connection. The lease
     * returns to the pool on completion, on failure, and when the consumer
     * abandons the generator early.
     *
     * @return Generator<int, array<string, int|float|string|bool|null>>
     *
     * @throws \Waffle\Commons\Contracts\Data\Exception\DatabaseExceptionInterface
     *         When the pool cannot dispense a connection, or the statement or a
     *         cursor read fails.
     */
    public function stream(RelationalConnectionPoolInterface $pool, CompiledQuery $compiled): Generator
    {
        $lease = $pool->acquire();

        try {
            $statement = $this->execute($lease->pdo(), $compiled);

            while (($row = $this->fetchNext($statement)) !== null) {
                yield $row;
            }

            $this->close($statement);
        } finally {
            $pool->release($lease);
        }
    }

    /**
     * Run a compiled mutation on a pooled connection (inside its own transaction
     * unless an outer one is open, DBAL-01), always returning the connection.
     *
     * @throws \Waffle\Commons\Contracts\Data\Exception\DatabaseExceptionInterface
     *         When the pool cannot dispense a connection, or a statement
     *         cannot be prepared or executed.
     */
    public function writeOn(RelationalConnectionPoolInterface $pool, CompiledWrite|CompiledSave $compiled): void
    {
        $lease = $pool->acquire();

        try {
            $this->write($lease->pdo(), $compiled);
        } finally {
            $pool->release($lease);
        }
    }

    /**
     * Run a compiled mutation, or the statements of a save by identity, inside a
     * transaction, rolling back on failure.
     *
     * DBAL-01: when an outer transaction is already open (the failsafe
     * TransactionIsolationMiddleware pinned this connection and began one), the
     * write enlists in it — never opens or commits a nested one. The outer scope
     * owns the commit/rollback, so this write is rolled back with the request on
     * failure.
     *
     * @throws DatabaseException When a statement cannot be prepared or executed.
     */
    public function write(PDO $connection, CompiledWrite|CompiledSave $compiled): void
    {
        $ownsTransaction = !$connection->inTransaction();

        try {
            if ($ownsTransaction) {
                $connection->beginTransaction();
            }

            $compiled instanceof CompiledSave
                ? $this->save($connection, $compiled)
                : $this->run($connection, $compiled);

            if ($ownsTransaction) {
                $connection->commit();
            }
        } catch (PDOException $error) {
            $this->rollBack($connection, $ownsTransaction);

            throw DatabaseException::fromThrowable($error, 'Failed to execute the compiled write.');
        } catch (DatabaseException $error) {
            $this->rollBack($connection, $ownsTransaction);

            throw $error;
        }
    }

    /**
     * Save a row under its identity where the engine has no upsert limited to it (MySQL, MariaDB). The row is
     * inserted, or the record that stands in the way is locked and left as it is; the update then reaches the record
     * of the identity and no other. When there is none, the record in the way is another one, which holds a unique
     * value of the row, and the plain insert fails with the server's own error.
     *
     * Looking the identity up first would be the obvious way, and fails under load inside an open transaction: a
     * locking read of a missing record blocks the inserts around it, so two creations wait for each other; and after
     * a plain read, MariaDB 11.6.2 and later refuse to write a record another transaction has changed since.
     *
     * @throws PDOException      When a write cannot be executed.
     * @throws DatabaseException When the look-up fails, or a connection in silent mode refuses a write.
     */
    private function save(PDO $connection, CompiledSave $save): void
    {
        $this->run($connection, $save->reserve);

        // No changed row can also mean the same values again, as right after the insert: the record's presence settles it.
        if ($this->run($connection, $save->update) > 0 || $this->matches($connection, $save->lookUp)) {
            return;
        }

        $this->run($connection, $save->insert);
    }

    /**
     * Prepare, bind and execute one mutation, and return the number of rows the driver says it changed.
     *
     * @throws PDOException      When the statement cannot be executed.
     * @throws DatabaseException When a connection in silent mode cannot prepare or execute it.
     */
    private function run(PDO $connection, CompiledWrite $compiled): int
    {
        $statement = $connection->prepare($compiled->sql);
        if ($statement === false) {
            throw new DatabaseException('Failed to prepare the compiled write.');
        }

        $this->bind($statement, $compiled->parameters);
        if (!$statement->execute()) {
            throw new DatabaseException('Failed to execute the compiled write.');
        }

        return $statement->rowCount();
    }

    /**
     * Whether a look-up finds a record.
     *
     * @throws DatabaseException When the statement cannot be prepared or executed.
     */
    private function matches(PDO $connection, CompiledQuery $lookUp): bool
    {
        return $this->fetchAll($connection, $lookUp) !== [];
    }

    /**
     * Bind with explicit driver types: `execute(array)` would send every operand
     * as a string, which strict engines reject — on PostgreSQL a boolean operand
     * would arrive as the invalid literal ''.
     *
     * @param list<int|float|string|bool|null> $parameters
     *
     * @throws PDOException When the driver rejects a binding.
     */
    private function bind(PDOStatement $statement, array $parameters): void
    {
        foreach ($parameters as $index => $value) {
            $statement->bindValue($index + 1, $value, match (true) {
                $value === null => PDO::PARAM_NULL,
                is_bool($value) => PDO::PARAM_BOOL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            });
        }
    }

    /**
     * Roll back the transaction this write opened (RFC-022 §6). A connection
     * already severed mid-flight cannot roll back — it is left for the pool's
     * ping-before-dispense / reset cycle to reap.
     */
    private function rollBack(PDO $connection, bool $ownsTransaction): void
    {
        if (!$ownsTransaction || !$connection->inTransaction()) {
            return;
        }

        try {
            $connection->rollBack();
        } catch (PDOException) {
            // Connection is already broken; the pool reaps it on next dispense.
        }
    }
}
