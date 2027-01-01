<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Compiler;

use InvalidArgumentException;

use function explode;
use function preg_match;
use function str_starts_with;

/**
 * The check every Mongo collection and field name passes before it becomes a
 * namespace or a BSON key. It refuses only what is dangerous or ambiguous: a
 * segment starting with `$` (read as a query operator: `$expr`, `$where`), an
 * empty segment, NUL and other control characters or whitespace, and a
 * collection in the reserved `system.` namespace. Every other name Mongo takes
 * stays legal (`first-name`, `prénom`, `2fa`), and dotted names stay allowed,
 * one checked segment per level, so nested document paths keep working.
 *
 * @internal Used by the Mongo compiler and repository; not part of the
 *           component's public API.
 */
final readonly class MongoName
{
    /** ASCII control characters, space and DEL: never part of a safe name. */
    private const string FORBIDDEN_PATTERN = '/[\x00-\x20\x7F]/';

    /**
     * Validate a collection name, never a reserved `system.` collection.
     *
     * @throws InvalidArgumentException When the name is refused.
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
     * @throws InvalidArgumentException When a segment is refused.
     */
    public static function field(string $field): string
    {
        self::check($field, 'field');

        return $field;
    }

    /**
     * @throws InvalidArgumentException When a segment is empty, starts with `$`,
     *         or holds a control character or whitespace.
     */
    private static function check(string $name, string $label): void
    {
        foreach (explode('.', $name) as $segment) {
            if (
                $segment === ''
                || str_starts_with($segment, '$')
                || preg_match(self::FORBIDDEN_PATTERN, $segment) !== 0
            ) {
                throw new InvalidArgumentException(
                    'Invalid Mongo '
                    . $label
                    . ' name: no dotted segment may be empty, start with "$", or hold a control character or '
                    . 'whitespace.',
                );
            }
        }
    }
}
