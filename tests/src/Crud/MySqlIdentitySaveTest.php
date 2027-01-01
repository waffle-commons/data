<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Crud;

use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Waffle\Commons\Contracts\Data\Exception\DatabaseExceptionInterface;
use Waffle\Commons\Data\Compiler\SQLCompiler;
use Waffle\Commons\Data\Compiler\SQLDialect;
use Waffle\Commons\Data\Compiler\SQLWriteCompiler;
use Waffle\Commons\Data\Connection\PDOConnectionPool;
use Waffle\Commons\Data\Repository\SQLRepository;
use Waffle\Commons\Data\Repository\SQLStatementExecutor;
use WaffleTests\Commons\Data\AbstractTestCase;
use WaffleTests\Commons\Data\Fixture\MySqlSandbox;
use WaffleTests\Commons\Data\Fixture\PersonMapper;
use WaffleTests\Commons\Data\Fixture\PersonRow;

/**
 * `save()` with an identity, on real MySQL and MariaDB servers and a table with a second unique column. Neither
 * engine has an upsert limited to the identity: `ON DUPLICATE KEY UPDATE` fires on any unique index. What must hold:
 * another record is never changed, and `save()` never returns without persisting.
 *
 * {@see MySqlSaveConcurrencyTest} holds the same save to several processes at once.
 */
#[CoversClass(SQLRepository::class)]
#[CoversClass(SQLStatementExecutor::class)]
#[CoversClass(SQLWriteCompiler::class)]
final class MySqlIdentitySaveTest extends AbstractTestCase
{
    private const string DATABASE = 'waffle_identity_save';

    private const string TABLE =
        'CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(64) NOT NULL UNIQUE, score DOUBLE,'
            . ' touched_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6))';

    private ?PDO $observer = null;

    #[\Override]
    protected function tearDown(): void
    {
        $this->observer?->exec('DROP DATABASE IF EXISTS ' . self::DATABASE);
        $this->observer = null;

        parent::tearDown();
    }

    /**
     * Each server twice: PDO reports the changed rows of an update, or the matched ones when the application asks for
     * them, and the save may not depend on it.
     *
     * @return iterable<string, array{string, SQLDialect, bool}>
     */
    public static function engines(): iterable
    {
        yield 'MySQL' => [MySqlSandbox::mySqlHost(), SQLDialect::MySQL, false];
        yield 'MySQL, matched rows' => [MySqlSandbox::mySqlHost(), SQLDialect::MySQL, true];
        yield 'MariaDB' => [MySqlSandbox::mariaDbHost(), SQLDialect::MariaDB, false];
        yield 'MariaDB, matched rows' => [MySqlSandbox::mariaDbHost(), SQLDialect::MariaDB, true];
    }

    #[DataProvider('engines')]
    public function testSaveInsertsThenUpdatesTheRecordOfItsIdentity(
        string $host,
        SQLDialect $dialect,
        bool $found,
    ): void {
        $this->sandbox($host);
        $repository = self::repository(self::pool($host, $found), $dialect);

        $repository->save(new PersonRow(7, 'ada', 1.0));
        self::assertSame([[7, 'ada', 1.0]], $this->rows());

        $repository->save(new PersonRow(7, 'ada lovelace', 2.0));
        self::assertSame([[7, 'ada lovelace', 2.0]], $this->rows());

        // No row changes when the values are the same: the record is there all the same.
        $repository->save(new PersonRow(7, 'ada lovelace', 2.0));
        self::assertSame([[7, 'ada lovelace', 2.0]], $this->rows());
    }

    #[DataProvider('engines')]
    public function testANewRecordNeverRewritesTheOwnerOfAUniqueValue(
        string $host,
        SQLDialect $dialect,
        bool $found,
    ): void {
        $this->sandbox($host);
        $repository = self::repository(self::pool($host, $found), $dialect);
        $repository->save(new PersonRow(1, 'ada', 1.0));

        $refused = self::refusalOf($repository, new PersonRow(2, 'ada', 9.0));

        self::assertSame('23000', $refused?->getSqlState());
        self::assertSame([[1, 'ada', 1.0]], $this->rows());
    }

    #[DataProvider('engines')]
    public function testAnUpdateToATakenValueFailsAndChangesNothing(
        string $host,
        SQLDialect $dialect,
        bool $found,
    ): void {
        $this->sandbox($host);
        $repository = self::repository(self::pool($host, $found), $dialect);
        $repository->save(new PersonRow(1, 'ada', 1.0));
        $repository->save(new PersonRow(2, 'grace', 2.0));

        $refused = self::refusalOf($repository, new PersonRow(2, 'ada', 9.0));

        self::assertSame('23000', $refused?->getSqlState());
        self::assertSame([[1, 'ada', 1.0], [2, 'grace', 2.0]], $this->rows());
    }

    #[DataProvider('engines')]
    public function testAnIdentityThatIsNotTheFirstUniqueIndexIsHeldToTheSameRules(
        string $host,
        SQLDialect $dialect,
        bool $found,
    ): void {
        // The server meets the taken name before the identity, whose own record exists as well.
        $this->sandbox(
            $host,
            'CREATE TABLE people (number INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(64) NOT NULL,'
            . ' id INT NOT NULL, score DOUBLE, UNIQUE KEY (name), UNIQUE KEY (id))',
        );
        $repository = self::repository(self::pool($host, $found), $dialect);
        $repository->save(new PersonRow(1, 'ada', 1.0));
        $repository->save(new PersonRow(2, 'grace', 2.0));

        $refused = self::refusalOf($repository, new PersonRow(2, 'ada', 9.0));

        self::assertSame('23000', $refused?->getSqlState());
        self::assertSame([[1, 'ada', 1.0], [2, 'grace', 2.0]], $this->rows());
    }

    #[DataProvider('engines')]
    public function testARefusedSaveLeavesTheOtherRecordAsItWasWhenItsTransactionGoesOn(
        string $host,
        SQLDialect $dialect,
        bool $found,
    ): void {
        $observer = $this->sandbox($host);
        $observer->exec("INSERT INTO people VALUES (1, 'ada', 1.0, '2020-01-01 00:00:00')");
        $pool = self::pool($host, $found);
        $connection = $pool->beginRequestScope()->pdo();
        $connection->beginTransaction();

        self::assertNotNull(self::refusalOf(self::repository($pool, $dialect), new PersonRow(2, 'ada', 9.0)));
        $connection->commit();

        // The timestamp the server sets by itself on a change included.
        self::assertSame([[1, 'ada', 1.0, '2020-01-01 00:00:00.000000']], $this->rows('id, name, score, touched_at'));
    }

    #[DataProvider('engines')]
    public function testTwoOpenTransactionsCreateRecordsWithoutWaitingForEachOther(
        string $host,
        SQLDialect $dialect,
        bool $found,
    ): void {
        // An UPDATE that finds nothing locks the gap where the row would go: had the save begun with one, two
        // creations with growing identities, each in its transaction, would wait for each other.
        $this->sandbox($host);
        $first = self::pool($host, $found);
        $second = self::pool($host, $found);
        $firstConnection = $first->beginRequestScope()->pdo();
        $firstConnection->beginTransaction();
        $secondConnection = $second->beginRequestScope()->pdo();
        $secondConnection->beginTransaction();

        self::repository($first, $dialect)->save(new PersonRow(10, 'ada', 1.0));
        self::repository($second, $dialect)->save(new PersonRow(11, 'grace', 2.0));
        $firstConnection->commit();
        $secondConnection->commit();

        self::assertSame([[10, 'ada', 1.0], [11, 'grace', 2.0]], $this->rows());
    }

    public function testMySqlUpdatesARecordCreatedSinceTheTransactionRead(): void
    {
        [$pool, $connection, $observer] = $this->inATransactionThatHasRead(MySqlSandbox::mySqlHost());
        $observer->exec("INSERT INTO people (id, name, score) VALUES (7, 'created meanwhile', 1.0)");

        self::repository($pool, SQLDialect::MySQL)->save(new PersonRow(7, 'ada', 2.0));
        $connection->commit();

        self::assertSame([[7, 'ada', 2.0]], $this->rows());
    }

    public function testMySqlInsertsARecordDeletedSinceTheTransactionRead(): void
    {
        [$pool, $connection, $observer] = $this->inATransactionThatHasRead(
            MySqlSandbox::mySqlHost(),
            "INSERT INTO people (id, name, score) VALUES (7, 'soon deleted', 1.0)",
        );
        $observer->exec('DELETE FROM people WHERE id = 7');

        self::repository($pool, SQLDialect::MySQL)->save(new PersonRow(7, 'ada', 2.0));
        $connection->commit();

        self::assertSame([[7, 'ada', 2.0]], $this->rows());
    }

    public function testMariaDbsRefusalToWriteARecordChangedSinceTheTransactionReadIsReported(): void
    {
        [$pool, $connection, $observer] = $this->inATransactionThatHasRead(MySqlSandbox::mariaDbHost());
        $observer->exec("INSERT INTO people (id, name, score) VALUES (7, 'created meanwhile', 1.0)");

        $refused = self::refusalOf(self::repository($pool, SQLDialect::MariaDB), new PersonRow(7, 'ada', 2.0));
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }

        self::assertStringContainsString('Record has changed since last read', (string) $refused?->getPrevious());
        self::assertSame([[7, 'created meanwhile', 1.0]], $this->rows());
    }

    /**
     * @param SQLRepository<PersonRow> $repository
     */
    private static function refusalOf(SQLRepository $repository, PersonRow $entity): ?DatabaseExceptionInterface
    {
        try {
            $repository->save($entity);
        } catch (DatabaseExceptionInterface $refusal) {
            return $refusal;
        }

        return null;
    }

    /**
     * @return SQLRepository<PersonRow>
     */
    private static function repository(PDOConnectionPool $pool, SQLDialect $dialect): SQLRepository
    {
        return new SQLRepository(
            $pool,
            PersonRow::class,
            new SQLCompiler($dialect),
            new PersonMapper(),
            new SQLWriteCompiler($dialect),
        );
    }

    private static function pool(string $host, bool $found = false): PDOConnectionPool
    {
        return new PDOConnectionPool(static fn(): PDO => MySqlSandbox::connect($host, self::DATABASE, [
            \Pdo\Mysql::ATTR_FOUND_ROWS => $found,
        ]));
    }

    /**
     * Pins the pool's connection, opens a transaction on it, as TransactionIsolationMiddleware does, and reads once:
     * from there on, a plain read sees the table as it was (REPEATABLE READ, the default of both engines).
     *
     * @return array{PDOConnectionPool, PDO, PDO} The pool, its connection, and the connection of the others.
     */
    private function inATransactionThatHasRead(string $host, string $before = 'DO 1'): array
    {
        $observer = $this->sandbox($host);
        $observer->exec($before);
        $pool = self::pool($host);
        $connection = $pool->beginRequestScope()->pdo();
        $connection->beginTransaction();
        $connection->prepare('SELECT COUNT(*) FROM people')->execute();

        return [$pool, $connection, $observer];
    }

    private function sandbox(string $host, string $table = self::TABLE): PDO
    {
        try {
            $this->observer = MySqlSandbox::create($host, self::DATABASE, $table);
        } catch (PDOException $failure) {
            self::markTestSkipped("No server answers at {$host}: {$failure->getMessage()}");
        }

        return $this->observer;
    }

    /**
     * @return list<array<int, int|float|string>>
     */
    private function rows(string $columns = 'id, name, score'): array
    {
        $statement = $this->observer?->query("SELECT {$columns} FROM people ORDER BY id");
        if (!$statement instanceof PDOStatement) {
            self::fail('The table could not be read.');
        }

        /** @var list<array<int, int|float|string>> */
        return $statement->fetchAll(PDO::FETCH_NUM);
    }
}
