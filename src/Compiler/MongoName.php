<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Compiler;

use InvalidArgumentException;

use function explode;
use function preg_match;
use function str_starts_with;

/**
 * The allow-list every Mongo collection and field name passes before it becomes
 * a namespace or a BSON key, as the SQL, CQL and GraphQL compilers check theirs:
 * a name starting with `$` would otherwise be read as a query operator (`$expr`,
 * `$where`). Dotted names stay allowed, one checked segment per level, so nested
 * document paths keep working.
 */
final readonly class MongoName
{
    /**
     * One segment of a (possibly dotted) name. The `D` modifier keeps `$` from
     * matching before a trailing newline.
     */
    private const string SEGMENT_PATTERN = '/^[a-zA-Z_][a-zA-Z0-9_]*$/D';

    /**
     * Validate a collection name: dotted segments of ASCII letters, digits and
     * underscores, never a reserved `system.` collection.
     *
     * @throws InvalidArgumentException When the name falls outside the allow-list.
     */
    public static function collection(string $collection): string
    {
        self::check($collection, 'collection');
        if (str_starts_with($collection, 'system.')) {
            throw new InvalidArgumentException('Invalid Mongo collection name: "system." collections are reserved.');
        }

        return $collection;
    }

    /**
     * Validate a field name or dotted field path, so it can never act as an
     * operator key in a filter, projection, sort or written document.
     *
     * @throws InvalidArgumentException When a segment falls outside the allow-list.
     */
    public static function field(string $field): string
    {
        self::check($field, 'field');

        return $field;
    }

    /**
     * @throws InvalidArgumentException When a segment is empty or holds a
     *         character outside the ASCII letter/digit/underscore allow-list.
     */
    private static function check(string $name, string $label): void
    {
        foreach (explode('.', $name) as $segment) {
            if (preg_match(self::SEGMENT_PATTERN, $segment) !== 1) {
                throw new InvalidArgumentException(
                    'Invalid Mongo '
                    . $label
                    . ' name: each dotted segment must start with an ASCII letter or '
                    . 'underscore and contain only ASCII letters, digits, and underscores.',
                );
            }
        }
    }
}
