<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Compiler;

use function array_map;
use function array_pop;
use function array_shift;
use function explode;
use function preg_quote;
use function str_contains;
use function str_replace;

/**
 * Translates a SQL `LIKE` pattern into an anchored PCRE body (no delimiters)
 * whose cost stays linear in the value: `_` → `.`, every other character taken
 * literally (PCRE metacharacters and `/` escaped, so the pattern can never inject
 * regex behaviour), and `%` split the pattern into segments.
 *
 * A greedy `^a.*b.*c$` backtracks through every split of the value between its
 * wildcards. Here each inner segment is an atomic lazy group `(?>.*?seg)`: it
 * takes the leftmost place the segment fits and never revisits it. That keeps
 * `LIKE`'s meaning, because each segment has a fixed length, so its leftmost
 * place leaves the longest rest for the segments after it. Only the last
 * segment keeps one greedy `.*`, anchored at the end.
 *
 * @internal Shared by the Mongo compiler and the in-memory evaluator; not part of
 *           the component's public API.
 */
final readonly class LikeRegex
{
    public static function compile(string $pattern): string
    {
        while (str_contains($pattern, '%%')) {
            $pattern = str_replace('%%', '%', $pattern);
        }

        $segments = array_map(
            static fn(string $segment): string => str_replace('_', '.', preg_quote($segment, '/')),
            explode('%', $pattern),
        );

        $last = array_pop($segments);
        if ($segments === []) {
            return '^' . $last . '$';
        }

        $regex = '^' . array_shift($segments);
        foreach ($segments as $segment) {
            $regex .= '(?>.*?' . $segment . ')';
        }

        return $regex . '.*' . $last . '$';
    }
}
