<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Compiler;

use InvalidArgumentException;

use function str_contains;
use function str_replace;
use function strlen;
use function substr_count;

/**
 * Translates a SQL `LIKE` pattern into the anchored PCRE a Mongo `$regex` takes,
 * through {@see LikeRegex}: every character but `%` and `_` is taken literally,
 * and the inner wildcards become atomic lazy groups, so the server's work per
 * scanned document stays linear in the value instead of backtracking through
 * every split of it.
 *
 * The pattern is bounded too: a run of `%` collapses into one, and a pattern
 * longer than {@see self::MAX_LENGTH} bytes or holding more than
 * {@see self::MAX_WILDCARDS} wildcards is refused.
 *
 * @internal Used by {@see MongoCompiler}; not part of the component's public API.
 */
final readonly class MongoLikePattern
{
    /** The longest `LIKE` pattern, in bytes, that becomes a `$regex`. */
    public const int MAX_LENGTH = 256;

    /** The most `%` wildcards (after collapsing runs) a `LIKE` pattern may hold. */
    public const int MAX_WILDCARDS = 4;

    /**
     * @throws InvalidArgumentException When the pattern is too long or holds too
     *         many wildcards.
     */
    public static function toRegex(string $pattern): string
    {
        if (strlen($pattern) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('A Mongo LIKE pattern may hold at most ' . self::MAX_LENGTH . ' bytes.');
        }

        while (str_contains($pattern, '%%')) {
            $pattern = str_replace('%%', '%', $pattern);
        }

        if (substr_count($pattern, '%') > self::MAX_WILDCARDS) {
            throw new InvalidArgumentException(
                'A Mongo LIKE pattern may hold at most ' . self::MAX_WILDCARDS . ' "%" wildcards.',
            );
        }

        return LikeRegex::compile($pattern);
    }
}
