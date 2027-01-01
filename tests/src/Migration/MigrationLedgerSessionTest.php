<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Migration;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\Data\Compiler\SQLDialect;
use Waffle\Commons\Data\Exception\DatabaseException;
use Waffle\Commons\Data\Migration\MigrationLedger;
use Waffle\Commons\Data\Migration\MigrationLedgerSession;
use WaffleTests\Commons\Data\AbstractTestCase;

use function array_keys;

/**
 * The ledger session on its own, with the connections the runner never hands
 * it: the pool always dispenses exception-mode handles, but the session takes
 * any PDO. The runner-level behaviour lives in {@see MigrationRunnerTest}.
 */
#[CoversClass(MigrationLedgerSession::class)]
final class MigrationLedgerSessionTest extends AbstractTestCase
{
    public function testALedgerRowWithoutAVersionIsSkipped(): void
    {
        $pdo = $this->sqlite(PDO::ERRMODE_EXCEPTION);
        $session = MigrationLedgerSession::open($pdo);
        // SQLite lets a non-INTEGER primary key hold NULL, so the ledger can carry
        // a row that names no version: it must never read as the version "".
        $pdo->exec('INSERT INTO waffle_migrations (version) VALUES (NULL)');
        $pdo->exec("INSERT INTO waffle_migrations (version) VALUES ('001_users')");

        self::assertSame(['001_users'], array_keys($session->appliedVersions()));
    }

    public function testOnASilentConnectionAnUnreadableLedgerReadsAsEmpty(): void
    {
        $pdo = $this->sqlite(PDO::ERRMODE_SILENT);
        // A ledger without its applied_at column cannot answer the ledger query;
        // in silent mode the driver reports that as false rather than throwing.
        $pdo->exec('CREATE TABLE waffle_migrations (version VARCHAR(255) PRIMARY KEY)');
        $pdo->exec("INSERT INTO waffle_migrations (version) VALUES ('001_users')");

        self::assertSame([], MigrationLedgerSession::open($pdo)->appliedVersions());
    }

    public function testOnASilentConnectionALedgerStatementThatCannotBePreparedRollsTheScriptBack(): void
    {
        $pdo = $this->sqlite(PDO::ERRMODE_SILENT);
        $session = MigrationLedgerSession::open($pdo, SQLDialect::SQLite);

        try {
            // The script drops the ledger, so the statement recording it cannot be prepared.
            $session->apply('001_drop_ledger', 'DROP TABLE waffle_migrations');
            self::fail('Expected a DatabaseException for the ledger statement that cannot be prepared.');
        } catch (DatabaseException $exception) {
            self::assertSame('Unable to update the migration log for "001_drop_ledger".', $exception->getMessage());
        }

        // The DROP ran inside the script's transaction and was undone with it.
        self::assertFalse($pdo->inTransaction());
        self::assertTrue($this->tableExists($pdo, 'waffle_migrations'));
    }

    public function testADriverThatCannotNameItselfGetsThePortableLedger(): void
    {
        $executed = [];
        $connection = self::createStub(PDO::class);
        $connection->method('getAttribute')->willThrowException(new PDOException('The driver cannot report its name.'));
        $connection
            ->method('exec')
            ->willReturnCallback(static function (string $sql) use (&$executed): int {
                $executed[] = $sql;

                return 0;
            });

        MigrationLedgerSession::open($connection);

        self::assertSame([new MigrationLedger()->createTable()], $executed);
    }

    private function sqlite(int $errorMode): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, $errorMode);

        return $pdo;
    }

    private function tableExists(PDO $pdo, string $table): bool
    {
        $statement = $pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?");
        if ($statement === false) {
            return false;
        }
        $statement->execute([$table]);

        return $statement->fetchColumn() !== false;
    }
}
