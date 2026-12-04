<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Repository;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\Data\Compiler\CompiledQuery;
use Waffle\Commons\Data\Exception\DatabaseException;
use Waffle\Commons\Data\Repository\SQLStatementExecutor;
use WaffleTests\Commons\Data\AbstractTestCase;

/**
 * The executor with a connection the component's own pool never dispenses: the
 * repository takes any {@see \Waffle\Commons\Contracts\Data\Connection\RelationalConnectionPoolInterface},
 * whose handles may be in silent error mode. Its pooled behaviour lives in
 * {@see SQLRepositoryTest} and the CRUD suite.
 */
#[CoversClass(SQLStatementExecutor::class)]
final class SQLStatementExecutorTest extends AbstractTestCase
{
    public function testAQueryASilentConnectionCannotPrepareStillFails(): void
    {
        // In silent mode a failed prepare returns false instead of throwing.
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Failed to prepare the compiled query.');

        new SQLStatementExecutor()->execute($pdo, new CompiledQuery('SELECT id FROM missing_table', []));
    }
}
