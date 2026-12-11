<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Migration;

use PDO;
use PDOException;
use Throwable;
use Waffle\Commons\Data\Compiler\SQLDialect;
use Waffle\Commons\Data\Exception\DatabaseException;
use Waffle\Commons\Data\Hydrator\RowNormaliser;

use function sprintf;

/**
 * The `waffle_migrations` ledger on one leased connection ([OPS-03], RFC-014):
 * it provisions the table, reads the recorded versions, and runs a script
 * together with its ledger statement in one transaction. The SQL text itself
 * comes from {@see MigrationLedger}.
 *
 * It lives for one runner call only, so the connection it holds never outlives
 * the lease.
 *
 * @internal A collaborator of {@see MigrationRunner}; not part of the component's
 *           public API.
 */
final readonly class MigrationLedgerSession
{
    private function __construct(
        private PDO $connection,
        private MigrationLedger $ledger,
    ) {}

    /**
     * Open the ledger on a connection, provisioning its table on first use.
     *
     * @param SQLDialect|null $dialect The ledger dialect; null reads it from the
     *        connection's PDO driver name.
     *
     * @throws DatabaseException When the log table cannot be provisioned.
     */
    public static function open(PDO $connection, ?SQLDialect $dialect = null): self
    {
        $session = new self($connection, self::ledgerFor($connection, $dialect));

        try {
            $connection->exec($session->ledger->createTable());
        } catch (Throwable $failure) {
            throw DatabaseException::fromThrowable($failure, 'Unable to ensure the migration log table exists.');
        }

        return $session;
    }

    /**
     * The recorded versions, each mapped to its `applied_at` text.
     *
     * @return array<string, string|null>
     *
     * @throws DatabaseException When the migration log cannot be read.
     */
    public function appliedVersions(): array
    {
        try {
            $statement = $this->connection->query($this->ledger->selectAll());
            if ($statement === false) {
                // `false` only occurs on a non-exception driver; treat it as "none".
                return [];
            }

            $rows = new RowNormaliser()->normaliseAll($statement->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable $failure) {
            throw DatabaseException::fromThrowable($failure, 'Unable to read the migration log.');
        }

        $applied = [];
        foreach ($rows as $row) {
            // Oracle reports unquoted column names in upper case.
            $version = $row['version'] ?? $row['VERSION'] ?? null;
            $appliedAt = $row['applied_at'] ?? $row['APPLIED_AT'] ?? null;
            if ($version === null) {
                continue;
            }

            $applied[(string) $version] = $appliedAt === null ? null : (string) $appliedAt;
        }

        return $applied;
    }

    /**
     * Apply an up script and record its version, in one transaction.
     *
     * @throws DatabaseException When the script fails (rolled back first).
     */
    public function apply(string $version, string $sql): void
    {
        $this->execute($this->ledger->insert(), $version, $sql, 'Migration');
    }

    /**
     * Run a down script and erase its version, in one transaction.
     *
     * @throws DatabaseException When the script fails (rolled back first).
     */
    public function revert(string $version, string $sql): void
    {
        $this->execute($this->ledger->delete(), $version, $sql, 'Rollback of');
    }

    private static function ledgerFor(PDO $connection, ?SQLDialect $dialect): MigrationLedger
    {
        if ($dialect !== null) {
            return new MigrationLedger($dialect);
        }

        try {
            return new MigrationLedger(MigrationLedger::dialectOf($connection));
        } catch (PDOException) {
            // A driver that cannot name itself gets the portable statements.
            return new MigrationLedger();
        }
    }

    /**
     * Run one script inside its own transaction, then apply the ledger statement
     * (record or erase the version) before committing.
     *
     * @throws DatabaseException When the script fails (the transaction is rolled
     *         back before this throws).
     */
    private function execute(string $ledgerSql, string $version, string $sql, string $action): void
    {
        try {
            $this->connection->beginTransaction();
            $this->connection->exec($sql);

            $statement = $this->connection->prepare($ledgerSql);
            if ($statement === false) {
                throw new DatabaseException(sprintf('Unable to update the migration log for "%s".', $version));
            }
            $statement->execute([$version]);

            // On MySQL, MariaDB and Oracle a DDL statement commits implicitly and ends
            // the transaction; PHP 8's commit() would then throw although the work
            // succeeded.
            if ($this->connection->inTransaction()) {
                $this->connection->commit();
            }
        } catch (Throwable $failure) {
            $this->rollBackQuietly();

            if ($failure instanceof DatabaseException) {
                throw $failure;
            }

            throw DatabaseException::fromThrowable($failure, sprintf(
                '%s "%s" failed and was rolled back; the run was aborted.',
                $action,
                $version,
            ));
        }
    }

    private function rollBackQuietly(): void
    {
        if (!$this->connection->inTransaction()) {
            return;
        }

        try {
            $this->connection->rollBack();
        } catch (Throwable) {
            // The transaction is already gone (e.g. a DDL statement triggered an
            // implicit commit on MySQL), so there is nothing left to undo. Swallow
            // it so the original failure is what surfaces to the caller.
        }
    }
}
