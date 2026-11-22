<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Migration;

use Waffle\Commons\Data\Exception\DatabaseException;

use function basename;
use function file_get_contents;
use function glob;
use function is_file;
use function preg_replace;
use function rtrim;
use function sort;
use function sprintf;
use function str_ends_with;
use function substr;
use function trim;

/**
 * Finds and reads the migration scripts of one directory ([OPS-03], RFC-014).
 *
 * A version `V` is the file `V.sql`; `V.down.sql`, when present, is its down
 * script and never a version of its own. A script holding only comments and
 * blank lines is refused, never returned: on PostgreSQL and SQLite it would run
 * as a no-op, so a scaffolded file left unedited (`make:migration`) would be
 * logged as applied, or as reverted, with no schema change.
 *
 * @internal A collaborator of {@see MigrationRunner}; not part of the component's
 *           public API.
 */
final readonly class MigrationScriptLocator
{
    public const string DOWN_SUFFIX = '.down.sql';

    public function __construct(
        private string $directory,
    ) {}

    /**
     * Discover migration scripts in deterministic version order, each with its
     * down script when one exists.
     *
     * @return array<string, array{up: string, down: string|null}>
     */
    public function discover(): array
    {
        $matches = glob(rtrim($this->directory, '/') . '/*.sql');
        if ($matches === false) {
            return [];
        }

        sort($matches);

        $migrations = [];
        foreach ($matches as $path) {
            if (str_ends_with($path, self::DOWN_SUFFIX)) {
                continue;
            }

            $down = substr($path, 0, -4) . self::DOWN_SUFFIX;
            $migrations[basename($path, '.sql')] = ['up' => $path, 'down' => is_file($down) ? $down : null];
        }

        return $migrations;
    }

    /**
     * @param array<string, array{up: string, down: string|null}> $discovered
     *
     * @throws DatabaseException When the version cannot be reverted.
     */
    public function downScriptOf(string $version, array $discovered): string
    {
        $scripts = $discovered[$version] ?? null;
        if ($scripts === null) {
            throw new DatabaseException(sprintf(
                'Cannot roll back "%s": it is recorded in the migration log but its script is no longer on disk.',
                $version,
            ));
        }

        if ($scripts['down'] === null) {
            throw new DatabaseException(sprintf(
                'Cannot roll back "%s": it has no down script (%s%s).',
                $version,
                $version,
                self::DOWN_SUFFIX,
            ));
        }

        return $scripts['down'];
    }

    /**
     * The SQL of one script, read once it is due to run.
     *
     * @throws DatabaseException When the file cannot be read or holds no SQL statement.
     */
    public function scriptOf(string $path): string
    {
        $sql = file_get_contents($path);
        if ($sql === false) {
            throw new DatabaseException(sprintf('Unable to read migration file "%s".', $path));
        }

        if (!self::hasStatement($sql)) {
            throw new DatabaseException(sprintf(
                'Migration file "%s" holds no SQL statement, only comments or blank lines: write it or delete it.',
                $path,
            ));
        }

        return $sql;
    }

    /**
     * Whether anything but `--` and `/* … *\/` comments, whitespace and semicolons is left.
     * A comment marker inside a string literal can only remove text after a statement has
     * started, so a real statement is never mistaken for an empty script.
     */
    private static function hasStatement(string $sql): bool
    {
        $code = preg_replace('~/\*.*?\*/|--[^\n]*~s', '', $sql);

        // A PCRE failure (backtrack limit) leaves the decision to the database engine.
        return $code === null || trim($code, " \t\n\r\0\x0B;") !== '';
    }
}
