<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Data\Compiler;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Waffle\Commons\Data\Compiler\CompiledSave;
use Waffle\Commons\Data\Compiler\CompiledWrite;
use Waffle\Commons\Data\Compiler\SQLDialect;
use Waffle\Commons\Data\Compiler\SQLWriteCompiler;
use WaffleTests\Commons\Data\AbstractTestCase;

#[CoversClass(SQLWriteCompiler::class)]
#[CoversClass(CompiledWrite::class)]
#[CoversClass(CompiledSave::class)]
final class SQLWriteCompilerTest extends AbstractTestCase
{
    private function compiler(): SQLWriteCompiler
    {
        return new SQLWriteCompiler(SQLDialect::PostgreSQL);
    }

    public function testCompileInsertEmitsParameterisedInsert(): void
    {
        $compiled = $this->compiler()->compileInsert('people', ['id' => 1, 'name' => 'ada', 'score' => 9.5]);

        self::assertSame('INSERT INTO "people" ("id", "name", "score") VALUES (?, ?, ?)', $compiled->sql);
        self::assertSame([1, 'ada', 9.5], $compiled->parameters);
    }

    public function testCompileUpdateExcludesTheIdentityColumnFromTheSetClause(): void
    {
        $compiled = $this->compiler()->compileUpdate('people', ['id' => 7, 'name' => 'ada', 'score' => 9.5], 'id', 7);

        self::assertSame('UPDATE "people" SET "name" = ?, "score" = ? WHERE "id" = ?', $compiled->sql);
        self::assertSame(['ada', 9.5, 7], $compiled->parameters);
    }

    public function testCompileDeleteTargetsTheIdentity(): void
    {
        $compiled = $this->compiler()->compileDelete('people', 'id', 42);

        self::assertSame('DELETE FROM "people" WHERE "id" = ?', $compiled->sql);
        self::assertSame([42], $compiled->parameters);
    }

    public function testInsertRejectsAnEmptyRow(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->compiler()->compileInsert('people', []);
    }

    /**
     * @return iterable<string, array{SQLDialect, string, list<int|float|string|bool|null>}>
     */
    public static function upsertProvider(): iterable
    {
        $onConflict =
            'INSERT INTO "people" ("id", "name", "score") VALUES (?, ?, ?) '
            . 'ON CONFLICT ("id") DO UPDATE SET "name" = excluded."name", "score" = excluded."score"';

        yield 'PostgreSQL' => [SQLDialect::PostgreSQL, $onConflict, [7, 'ada', 9.5]];
        yield 'SQLite' => [SQLDialect::SQLite, $onConflict, [7, 'ada', 9.5]];
        yield 'MSSQL' => [
            SQLDialect::MSSQL,
            'MERGE INTO [people] WITH (HOLDLOCK) AS tgt USING (VALUES (?, ?, ?)) AS src ([id], [name], [score]) '
                . 'ON tgt.[id] = src.[id] WHEN MATCHED THEN UPDATE SET [name] = src.[name], [score] = src.[score] '
                . 'WHEN NOT MATCHED THEN INSERT ([id], [name], [score]) VALUES (src.[id], src.[name], src.[score]);',
            [7, 'ada', 9.5],
        ];
        yield 'Oracle' => [
            SQLDialect::Oracle,
            'MERGE INTO "people" tgt USING (SELECT ? AS "id", ? AS "name", ? AS "score" FROM DUAL) src '
                . 'ON (tgt."id" = src."id") WHEN MATCHED THEN UPDATE SET "name" = src."name", "score" = src."score" '
                . 'WHEN NOT MATCHED THEN INSERT ("id", "name", "score") VALUES (src."id", src."name", src."score")',
            [7, 'ada', 9.5],
        ];
    }

    /**
     * @param list<int|float|string|bool|null> $parameters
     */
    #[DataProvider('upsertProvider')]
    public function testCompileUpsertWritesTheUpsertOfEachDialect(
        SQLDialect $dialect,
        string $sql,
        array $parameters,
    ): void {
        // D-095: an identity no record holds yet is inserted; a plain UPDATE wrote nothing.
        $compiler = new SQLWriteCompiler($dialect);
        $compiled = $compiler->compileUpsert('people', ['name' => 'ada', 'score' => 9.5], 'id', 7);

        self::assertTrue($compiler->upsertsByIdentity());
        self::assertSame($sql, $compiled->sql);
        self::assertSame($parameters, $compiled->parameters);
    }

    /**
     * @return iterable<string, array{SQLDialect}>
     */
    public static function dialectsWithoutAnUpsertByIdentity(): iterable
    {
        yield 'MySQL' => [SQLDialect::MySQL];
        yield 'MariaDB' => [SQLDialect::MariaDB];
    }

    #[DataProvider('dialectsWithoutAnUpsertByIdentity')]
    public function testADialectWhoseUpsertFiresOnAnyUniqueKeyIsRefused(SQLDialect $dialect): void
    {
        // ON DUPLICATE KEY UPDATE would rewrite the record that holds a taken e-mail.
        $compiler = new SQLWriteCompiler($dialect);
        self::assertFalse($compiler->upsertsByIdentity());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no upsert limited to the identity');
        $compiler->compileUpsert('people', ['name' => 'ada'], 'id', 7);
    }

    #[DataProvider('dialectsWithoutAnUpsertByIdentity')]
    public function testCompileSaveNeverUpdatesARecordButTheIdentitys(SQLDialect $dialect): void
    {
        $save = new SQLWriteCompiler($dialect)->compileSave('people', ['id' => 1, 'name' => 'ada'], 'id', 7);

        self::assertSame(
            'INSERT INTO `people` (`id`, `name`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `id` = `id`',
            $save->reserve->sql,
        );
        self::assertSame([7, 'ada'], $save->reserve->parameters);
        self::assertSame('UPDATE `people` SET `name` = ? WHERE `id` = ?', $save->update->sql);
        self::assertSame(['ada', 7], $save->update->parameters);
        self::assertSame('SELECT 1 FROM `people` WHERE `id` = ? FOR UPDATE', $save->lookUp->sql);
        self::assertSame([7], $save->lookUp->parameters);
        self::assertSame('INSERT INTO `people` (`id`, `name`) VALUES (?, ?)', $save->insert->sql);
        self::assertSame([7, 'ada'], $save->insert->parameters);
    }

    public function testCompileSaveRejectsARowWithNoNonIdentityColumn(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SQLWriteCompiler(SQLDialect::MySQL)->compileSave('people', ['id' => 1], 'id', 1);
    }

    public function testUpsertTakesTheIdentityItIsGivenOverTheRowsOwn(): void
    {
        $compiled = new SQLWriteCompiler(SQLDialect::SQLite)->compileUpsert(
            'people',
            ['id' => 1, 'name' => 'ada'],
            'id',
            7,
        );

        self::assertSame([7, 'ada'], $compiled->parameters);
    }

    public function testUpsertRejectsARowWithNoNonIdentityColumn(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->compiler()->compileUpsert('people', ['id' => 1], 'id', 1);
    }

    public function testUpdateRejectsARowWithNoNonIdentityColumn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('non-identity');
        $this->compiler()->compileUpdate('people', ['id' => 1], 'id', 1);
    }
}
