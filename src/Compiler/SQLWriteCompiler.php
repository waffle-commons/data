<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Compiler;

use InvalidArgumentException;

use function array_fill;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function implode;
use function sprintf;

/**
 * Compiles a mapper-produced row + identity into a parameterised
 * {@see CompiledWrite} (INSERT / UPDATE / upsert / DELETE).
 *
 * Every column name is quoted and escaped through the {@see SQLDialect} (closing
 * the identifier-injection vector) and every value is emitted as a `?`
 * placeholder bound separately by the driver (OWASP A03 — Injection). No caller
 * value is ever concatenated into the SQL text.
 */
final class SQLWriteCompiler
{
    public function __construct(
        private readonly SQLDialect $dialect = SQLDialect::MySQL,
    ) {}

    /**
     * @param array<string, int|float|string|bool|null> $row
     *
     * @throws InvalidArgumentException When the row is empty.
     */
    public function compileInsert(string $table, array $row): CompiledWrite
    {
        if ($row === []) {
            throw new InvalidArgumentException('Cannot INSERT an empty row.');
        }

        return new CompiledWrite($this->insertSql($table, $row), array_values($row));
    }

    /**
     * Builds `UPDATE … SET … WHERE {idField} = ?`. The identity column is never
     * part of the SET list, so a primary key is never rewritten.
     *
     * @param array<string, int|float|string|bool|null> $row
     *
     * @throws InvalidArgumentException When the row has no updatable column.
     */
    public function compileUpdate(string $table, array $row, string $idField, int|string $id): CompiledWrite
    {
        $assignments = [];
        $parameters = [];
        foreach ($row as $column => $value) {
            if ($column === $idField) {
                continue;
            }

            $assignments[] = $this->dialect->quoteIdentifier($column) . ' = ?';
            $parameters[] = $value;
        }

        if ($assignments === []) {
            throw new InvalidArgumentException('Cannot UPDATE without at least one non-identity column.');
        }

        $parameters[] = $id;

        $sql = sprintf(
            'UPDATE %s SET %s WHERE %s = ?',
            $this->dialect->quoteIdentifier($table),
            implode(', ', $assignments),
            $this->dialect->quoteIdentifier($idField),
        );

        return new CompiledWrite($sql, $parameters);
    }

    /**
     * Whether the dialect has an upsert limited to the identity, the one {@see self::compileUpsert()} builds.
     *
     * MySQL and MariaDB have none. `INSERT … ON DUPLICATE KEY UPDATE` fires on any unique index and cannot name one:
     * a new record whose e-mail is taken would rewrite the record that holds it. A save by identity is compiled
     * with {@see self::compileSave()} there.
     */
    public function upsertsByIdentity(): bool
    {
        return match ($this->dialect) {
            SQLDialect::MySQL, SQLDialect::MariaDB => false,
            SQLDialect::PostgreSQL, SQLDialect::SQLite, SQLDialect::MSSQL, SQLDialect::Oracle => true,
        };
    }

    /**
     * Builds the upsert of the dialect: the row is inserted, or the record that holds its identity is updated, so a
     * save with an identity persists whether or not a record with it exists (D-095). The identity column is never
     * part of the update, so a primary key is never rewritten, and a row that takes another record's value in a
     * unique column fails instead of touching that record.
     *
     *  - PostgreSQL, SQLite: `INSERT … ON CONFLICT ({idField}) DO UPDATE SET … = excluded.…`;
     *  - SQL Server: `MERGE … WITH (HOLDLOCK)`, so two concurrent upserts cannot both insert;
     *  - Oracle: `MERGE … USING (SELECT … FROM DUAL)`.
     *
     * @param array<string, int|float|string|bool|null> $row
     *
     * @throws InvalidArgumentException When the row has no column besides the identity, an identifier is malformed, or
     *                                  the dialect has no such upsert ({@see self::upsertsByIdentity()}).
     */
    public function compileUpsert(string $table, array $row, string $idField, int|string $id): CompiledWrite
    {
        $values = $this->identifiedRow($row, $idField, $id);

        return match ($this->dialect) {
            SQLDialect::MySQL, SQLDialect::MariaDB => throw new InvalidArgumentException(
                'MySQL and MariaDB have no upsert limited to the identity: ON DUPLICATE KEY UPDATE fires on any '
                . 'unique index and could rewrite another record. SQLRepository::save() runs the statements that are safe there.',
            ),
            SQLDialect::PostgreSQL, SQLDialect::SQLite => $this->upsertOnConflict($table, $values, $idField),
            SQLDialect::MSSQL => $this->mergeWithHoldLock($table, $values, $idField),
            SQLDialect::Oracle => $this->mergeFromDual($table, $values, $idField),
        };
    }

    /**
     * Compiles a save by identity for a dialect without an upsert limited to it. The first statement is the one use of
     * `ON DUPLICATE KEY UPDATE` that is safe on any unique index: it sets the identity to itself, so the record that
     * stands in the way is locked and keeps every value.
     *
     * @internal For the statement executor of {@see \Waffle\Commons\Data\Repository\SQLRepository}.
     *
     * @param array<string, int|float|string|bool|null> $row
     *
     * @throws InvalidArgumentException When the row has no column besides the identity, or an identifier is malformed.
     */
    public function compileSave(string $table, array $row, string $idField, int|string $id): CompiledSave
    {
        $values = $this->identifiedRow($row, $idField, $id);
        $insert = $this->compileInsert($table, $values);
        $identity = $this->dialect->quoteIdentifier($idField);

        return new CompiledSave(
            reserve: new CompiledWrite(
                sprintf('%s ON DUPLICATE KEY UPDATE %s = %s', $insert->sql, $identity, $identity),
                $insert->parameters,
            ),
            update: $this->compileUpdate($table, $values, $idField, $id),
            lookUp: new CompiledQuery(
                sprintf('SELECT 1 FROM %s WHERE %s = ? FOR UPDATE', $this->dialect->quoteIdentifier($table), $identity),
                [$id],
            ),
            insert: $insert,
        );
    }

    /** @throws InvalidArgumentException When the table or id-field identifier is malformed. */
    public function compileDelete(string $table, string $idField, int|string $id): CompiledWrite
    {
        $sql = sprintf(
            'DELETE FROM %s WHERE %s = ?',
            $this->dialect->quoteIdentifier($table),
            $this->dialect->quoteIdentifier($idField),
        );

        return new CompiledWrite($sql, [$id]);
    }

    /**
     * The identity first, then the row, whose own value for the identity column gives way.
     *
     * @param array<string, int|float|string|bool|null> $row
     *
     * @return non-empty-array<string, int|float|string|bool|null>
     *
     * @throws InvalidArgumentException When the row has no column besides the identity.
     */
    private function identifiedRow(array $row, string $idField, int|string $id): array
    {
        $values = [$idField => $id] + $row;
        if (count($values) < 2) {
            throw new InvalidArgumentException('Cannot UPSERT without at least one non-identity column.');
        }

        return $values;
    }

    /**
     * @param array<string, int|float|string|bool|null> $values
     *
     * @throws InvalidArgumentException When an identifier is malformed.
     */
    private function insertSql(string $table, array $values): string
    {
        return sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->dialect->quoteIdentifier($table),
            implode(', ', array_map($this->dialect->quoteIdentifier(...), array_keys($values))),
            implode(', ', array_fill(0, count($values), '?')),
        );
    }

    /**
     * PostgreSQL and SQLite (3.24 and later): the conflict target is the identity column.
     *
     * @param array<string, int|float|string|bool|null> $values The identity first, then the row.
     *
     * @throws InvalidArgumentException When an identifier is malformed.
     */
    private function upsertOnConflict(string $table, array $values, string $idField): CompiledWrite
    {
        $assignments = [];
        foreach (array_keys($values) as $column) {
            if ($column === $idField) {
                continue;
            }

            $quoted = $this->dialect->quoteIdentifier($column);
            $assignments[] = sprintf('%s = excluded.%s', $quoted, $quoted);
        }

        return new CompiledWrite(
            sprintf(
                '%s ON CONFLICT (%s) DO UPDATE SET %s',
                $this->insertSql($table, $values),
                $this->dialect->quoteIdentifier($idField),
                implode(', ', $assignments),
            ),
            array_values($values),
        );
    }

    /**
     * SQL Server: HOLDLOCK keeps the range locked from the match to the insert, so two concurrent upserts of one
     * identity cannot both insert. The statement ends with the semicolon MERGE requires.
     *
     * @param array<string, int|float|string|bool|null> $values The identity first, then the row.
     *
     * @throws InvalidArgumentException When an identifier is malformed.
     */
    private function mergeWithHoldLock(string $table, array $values, string $idField): CompiledWrite
    {
        [$columns, $updates, $inserted] = $this->mergeParts($values, $idField);
        $id = $this->dialect->quoteIdentifier($idField);

        return new CompiledWrite(
            sprintf(
                'MERGE INTO %s WITH (HOLDLOCK) AS tgt USING (VALUES (%s)) AS src (%s) ON tgt.%s = src.%s'
                . ' WHEN MATCHED THEN UPDATE SET %s WHEN NOT MATCHED THEN INSERT (%s) VALUES (%s);',
                $this->dialect->quoteIdentifier($table),
                implode(', ', array_fill(0, count($values), '?')),
                $columns,
                $id,
                $id,
                $updates,
                $columns,
                $inserted,
            ),
            array_values($values),
        );
    }

    /**
     * Oracle: the source row is selected from DUAL. No trailing semicolon, which the OCI driver refuses.
     *
     * @param array<string, int|float|string|bool|null> $values The identity first, then the row.
     *
     * @throws InvalidArgumentException When an identifier is malformed.
     */
    private function mergeFromDual(string $table, array $values, string $idField): CompiledWrite
    {
        [$columns, $updates, $inserted] = $this->mergeParts($values, $idField);
        $id = $this->dialect->quoteIdentifier($idField);
        $selected = [];
        foreach (array_keys($values) as $column) {
            $selected[] = '? AS ' . $this->dialect->quoteIdentifier($column);
        }

        return new CompiledWrite(
            sprintf(
                'MERGE INTO %s tgt USING (SELECT %s FROM DUAL) src ON (tgt.%s = src.%s)'
                . ' WHEN MATCHED THEN UPDATE SET %s WHEN NOT MATCHED THEN INSERT (%s) VALUES (%s)',
                $this->dialect->quoteIdentifier($table),
                implode(', ', $selected),
                $id,
                $id,
                $updates,
                $columns,
                $inserted,
            ),
            array_values($values),
        );
    }

    /**
     * The three lists both MERGE forms share: the column list, the updates of the non-identity columns from the
     * source, and the source columns an insert takes.
     *
     * @param array<string, int|float|string|bool|null> $values
     *
     * @return array{string, string, string}
     *
     * @throws InvalidArgumentException When an identifier is malformed.
     */
    private function mergeParts(array $values, string $idField): array
    {
        $columns = [];
        $updates = [];
        $inserted = [];
        foreach (array_keys($values) as $column) {
            $quoted = $this->dialect->quoteIdentifier($column);
            $columns[] = $quoted;
            $inserted[] = 'src.' . $quoted;
            if ($column !== $idField) {
                $updates[] = sprintf('%s = src.%s', $quoted, $quoted);
            }
        }

        return [implode(', ', $columns), implode(', ', $updates), implode(', ', $inserted)];
    }
}
