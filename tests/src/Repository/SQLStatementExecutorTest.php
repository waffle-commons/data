<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Repository;

use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\Data\Compiler\CompiledQuery;
use Waffle\Commons\Data\Compiler\CompiledSave;
use Waffle\Commons\Data\Compiler\CompiledWrite;
use Waffle\Commons\Data\Exception\DatabaseException;
use Waffle\Commons\Data\Repository\SQLStatementExecutor;
use WaffleTests\Commons\Data\AbstractTestCase;

/**
 * The executor with a connection the component's own pool never dispenses: the
 * repository takes any {@see \Waffle\Commons\Contracts\Data\Connection\RelationalConnectionPoolInterface},
 * whose handles may be in silent error mode. Its pooled behaviour lives in
 * {@see SQLRepositoryTest} and the CRUD suite.
 *
 * The save by identity of MySQL and MariaDB runs here on scripted statements, one test per path;
 * {@see \WaffleTests\Commons\Data\Crud\MySqlIdentitySaveTest} runs it on the servers.
 */
#[CoversClass(SQLStatementExecutor::class)]
#[CoversClass(CompiledSave::class)]
final class SQLStatementExecutorTest extends AbstractTestCase
{
    private const string RESERVE = 'reserve';
    private const string UPDATE = 'update';
    private const string LOOK_UP = 'look up';
    private const string INSERT = 'insert';

    /** @var list<string> The statements prepared, and where each transaction begins and ends. */
    private array $journal = [];

    public function testAQueryASilentConnectionCannotPrepareStillFails(): void
    {
        // In silent mode a failed prepare returns false instead of throwing.
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Failed to prepare the compiled query.');

        new SQLStatementExecutor()->execute(
            self::silentConnection(),
            new CompiledQuery('SELECT id FROM missing_table', []),
        );
    }

    public function testAWriteASilentConnectionRefusesStillFails(): void
    {
        // In silent mode a refused statement returns false: without this check, save() returned as if it had written.
        $pdo = self::silentConnection();
        $pdo->exec('CREATE TABLE people (id INTEGER PRIMARY KEY, name TEXT NOT NULL UNIQUE)');
        $pdo->exec("INSERT INTO people (id, name) VALUES (1, 'ada')");

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Failed to execute the compiled write.');

        new SQLStatementExecutor()->write(
            $pdo,
            new CompiledWrite('INSERT INTO people (id, name) VALUES (?, ?)', [
                2,
                'ada',
            ]),
        );
    }

    public function testAQueryASilentConnectionCannotExecuteStillFails(): void
    {
        $statement = self::createStub(PDOStatement::class);
        $statement->method('execute')->willReturn(false);
        $pdo = self::createStub(PDO::class);
        $pdo->method('prepare')->willReturn($statement);

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Failed to execute the compiled query.');

        new SQLStatementExecutor()->execute($pdo, new CompiledQuery('SELECT 1', []));
    }

    public function testAKnownIdentityIsUpdated(): void
    {
        $this->save([self::RESERVE => 0, self::UPDATE => 1]);

        self::assertSame(['begin', self::RESERVE, self::UPDATE, 'commit'], $this->journal);
    }

    public function testANewRecordIsNotTakenForALostOne(): void
    {
        // Right after its insert, the update has nothing to change. A save of the same values looks the same.
        $this->save([self::RESERVE => 1, self::UPDATE => 0, self::LOOK_UP => 1]);

        self::assertSame(['begin', self::RESERVE, self::UPDATE, self::LOOK_UP, 'commit'], $this->journal);
    }

    public function testInsideAnOuterTransactionTheSaveEnlistsInIt(): void
    {
        $this->save([self::RESERVE => 1, self::UPDATE => 0, self::LOOK_UP => 1], outer: true);

        self::assertSame([self::RESERVE, self::UPDATE, self::LOOK_UP], $this->journal);
    }

    public function testAUniqueValueAnotherRecordHoldsIsTheServersOwnRefusal(): void
    {
        $refusal = self::error('23000', 1062);

        try {
            $this->save([self::RESERVE => 0, self::UPDATE => 0, self::LOOK_UP => 0, self::INSERT => $refusal]);
            self::fail('The save was expected to fail.');
        } catch (DatabaseException $failure) {
            self::assertSame('23000', $failure->getSqlState());
            self::assertSame($refusal, $failure->getPrevious());
        }

        self::assertSame(
            ['begin', self::RESERVE, self::UPDATE, self::LOOK_UP, self::INSERT, 'rollBack'],
            $this->journal,
        );
    }

    public function testAFailedStatementEndsTheSave(): void
    {
        try {
            $this->save([self::RESERVE => self::error('40001', 1213)]);
            self::fail('The save was expected to fail.');
        } catch (DatabaseException $failure) {
            self::assertSame('40001', $failure->getSqlState());
        }

        self::assertSame(['begin', self::RESERVE, 'rollBack'], $this->journal);
    }

    /**
     * Runs a save whose statements answer as scripted: the number of rows found or changed, or a failure.
     *
     * @param array<string, int|PDOException> $script Each statement runs once at most: the journal shows it.
     * @param bool                            $outer  Whether a transaction is open already.
     *
     * @throws DatabaseException When the scripted save fails.
     */
    private function save(array $script, bool $outer = false): void
    {
        $open = $outer;
        $pdo = self::createStub(PDO::class);
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$open): bool {
            return $open;
        });
        $ends = ['begin' => 'beginTransaction', 'commit' => 'commit', 'rollBack' => 'rollBack'];
        foreach ($ends as $entry => $method) {
            $pdo->method($method)->willReturnCallback(function () use (&$open, $entry): bool {
                $this->journal[] = $entry;
                $open = $entry === 'begin';

                return true;
            });
        }
        $pdo->method('prepare')->willReturnCallback(function (string $sql) use ($script): PDOStatement {
            $this->journal[] = $sql;

            return self::statement($script[$sql] ?? self::fail("Unexpected statement: {$sql}"));
        });

        new SQLStatementExecutor()->write(
            $pdo,
            new CompiledSave(
                reserve: new CompiledWrite(self::RESERVE, [7, 'ada']),
                update: new CompiledWrite(self::UPDATE, ['ada', 7]),
                lookUp: new CompiledQuery(self::LOOK_UP, [7]),
                insert: new CompiledWrite(self::INSERT, [7, 'ada']),
            ),
        );
    }

    private static function statement(int|PDOException $answer): PDOStatement
    {
        $statement = self::createStub(PDOStatement::class);
        if ($answer instanceof PDOException) {
            $statement->method('execute')->willThrowException($answer);

            return $statement;
        }

        $statement->method('execute')->willReturn(true);
        $statement->method('rowCount')->willReturn($answer);
        $statement->method('fetchAll')->willReturn($answer === 0 ? [] : [['1' => 1]]);

        return $statement;
    }

    private static function error(string $sqlState, int $code): PDOException
    {
        $error = new PDOException('scripted failure');
        $error->errorInfo = [$sqlState, $code, 'scripted failure'];

        return $error;
    }

    private static function silentConnection(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

        return $pdo;
    }
}
