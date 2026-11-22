<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Compiler;

use InvalidArgumentException;
use Waffle\Commons\Contracts\Data\Enum\Direction;
use Waffle\Commons\Contracts\Data\Enum\Operator;
use Waffle\Commons\Contracts\Data\Query\ComparisonInterface;
use Waffle\Commons\Contracts\Data\Query\QueryInterface;

use function explode;
use function preg_match;
use function preg_quote;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr_count;

/**
 * Compiles an SQR {@see QueryInterface} into a {@see CompiledMongoQuery}.
 *
 * MongoDB is a document store with a capable server-side query engine, so — in
 * contrast to the Firestore compiler — every predicate is translated into a
 * native filter document and pushed down; nothing is deferred to in-memory
 * processing. Operators map onto Mongo query operators (`$eq`, `$ne`, `$gt`,
 * `$gte`, `$lt`, `$lte`, `$in`, `$nin`) and a SQL `LIKE` becomes an anchored
 * `$regex`. No value is ever concatenated into a query string: the filter is a
 * structured document the driver binds as data.
 *
 * Every collection and field name is checked against an allow-list before it
 * becomes a BSON key or a namespace, as the SQL, CQL and GraphQL compilers do:
 * a name starting with `$` would otherwise be read as a query operator.
 */
final class MongoCompiler
{
    /**
     * One segment of a (possibly dotted) name. The `D` modifier keeps `$` from
     * matching before a trailing newline.
     */
    private const string SEGMENT_PATTERN = '/^[a-zA-Z_][a-zA-Z0-9_]*$/D';

    /** The longest `LIKE` pattern, in bytes, that becomes a `$regex`. */
    private const int MAX_LIKE_LENGTH = 256;

    /** The most `%` wildcards (after collapsing runs) a `LIKE` pattern may hold. */
    private const int MAX_LIKE_WILDCARDS = 4;

    /**
     * @throws InvalidArgumentException When the query has no source collection,
     *         a name falls outside the allow-list, or a `LIKE` pattern is too costly.
     */
    public function compile(QueryInterface $query): CompiledMongoQuery
    {
        $collection = $query->from;
        if ($collection === null) {
            throw new InvalidArgumentException('A Mongo query requires a source collection; call Query::from().');
        }

        return new CompiledMongoQuery(
            $this->collection($collection),
            $this->filter($query),
            new MongoFindOptions($this->projection($query), $this->sort($query), $query->limit, $query->offset),
        );
    }

    /**
     * Validate a collection name: dotted segments of ASCII letters, digits and
     * underscores, never a reserved `system.` collection.
     *
     * @throws InvalidArgumentException When the name falls outside the allow-list.
     */
    public function collection(string $collection): string
    {
        $this->name($collection, 'collection');
        if (str_starts_with($collection, 'system.')) {
            throw new InvalidArgumentException('Invalid Mongo collection name: "system." collections are reserved.');
        }

        return $collection;
    }

    /**
     * Validate a field name or dotted field path, so it can never act as an
     * operator key (`$expr`, `$where`) in a filter, projection or sort.
     *
     * @throws InvalidArgumentException When a segment falls outside the allow-list.
     */
    public function field(string $field): string
    {
        $this->name($field, 'field');

        return $field;
    }

    /**
     * @throws InvalidArgumentException When a segment is empty or holds a
     *         character outside the ASCII letter/digit/underscore allow-list.
     */
    private function name(string $name, string $label): void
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

    /**
     * @return array<string, array<string, int|float|string|bool|null|list<int|float|string|bool|null>>>
     *
     * @throws InvalidArgumentException When a field name falls outside the allow-list
     *         or a `LIKE` pattern is too costly.
     */
    private function filter(QueryInterface $query): array
    {
        $filter = [];

        foreach ($query->criteria as $comparison) {
            // Merge every predicate on a field into one operator document so
            // `gt` AND `lt` on the same field coexist instead of overwriting.
            $field = $this->field($comparison->field);
            $document = $filter[$field] ?? [];
            $document[$this->operator($comparison->operator)] = $this->operand($comparison);
            $filter[$field] = $document;
        }

        return $filter;
    }

    private function operator(Operator $operator): string
    {
        return match ($operator) {
            Operator::Equal => '$eq',
            Operator::NotEqual => '$ne',
            Operator::GreaterThan => '$gt',
            Operator::GreaterThanOrEqual => '$gte',
            Operator::LessThan => '$lt',
            Operator::LessThanOrEqual => '$lte',
            Operator::In => '$in',
            Operator::NotIn => '$nin',
            Operator::Like => '$regex',
        };
    }

    /**
     * @return int|float|string|bool|null|list<int|float|string|bool|null>
     *
     * @throws InvalidArgumentException When a `LIKE` pattern is too costly.
     */
    private function operand(ComparisonInterface $comparison): int|float|string|bool|array|null
    {
        if ($comparison->operator === Operator::Like) {
            return $this->likeToRegex($comparison->values[0] ?? null);
        }

        if ($comparison->operator->isSetOperator()) {
            // $in / $nin take the full value list, which Mongo binds as-is.
            return $comparison->values;
        }

        // Scalar operators carry a single operand.
        return $comparison->values[0] ?? null;
    }

    /**
     * Translate a SQL `LIKE` pattern into an anchored PCRE: `%` → `.*`, `_` → `.`,
     * every other character taken literally (PCRE metacharacters escaped), so the
     * pattern can never inject regex behaviour.
     *
     * Its cost is bounded too: a run of `%` collapses into one, and a pattern
     * longer than {@see self::MAX_LIKE_LENGTH} bytes or holding more than
     * {@see self::MAX_LIKE_WILDCARDS} wildcards is refused, since each `.*`
     * multiplies the backtracking the server does on every document.
     *
     * @throws InvalidArgumentException When the pattern is too long or holds too
     *         many wildcards.
     */
    private function likeToRegex(int|float|string|bool|null $pattern): string
    {
        $pattern = (string) $pattern;
        if (strlen($pattern) > self::MAX_LIKE_LENGTH) {
            throw new InvalidArgumentException(
                'A Mongo LIKE pattern may hold at most ' . self::MAX_LIKE_LENGTH . ' bytes.',
            );
        }

        while (str_contains($pattern, '%%')) {
            $pattern = str_replace('%%', '%', $pattern);
        }

        if (substr_count($pattern, '%') > self::MAX_LIKE_WILDCARDS) {
            throw new InvalidArgumentException(
                'A Mongo LIKE pattern may hold at most ' . self::MAX_LIKE_WILDCARDS . ' "%" wildcards.',
            );
        }

        $literal = preg_quote($pattern, '/');

        return '^' . str_replace(['%', '_'], ['.*', '.'], $literal) . '$';
    }

    /**
     * @return array<string, int>
     *
     * @throws InvalidArgumentException When a field name falls outside the allow-list.
     */
    private function projection(QueryInterface $query): array
    {
        $projection = [];
        foreach ($query->fields as $field) {
            $projection[$this->field($field)] = 1;
        }

        return $projection;
    }

    /**
     * @return array<string, int>
     *
     * @throws InvalidArgumentException When a field name falls outside the allow-list.
     */
    private function sort(QueryInterface $query): array
    {
        $sort = [];
        foreach ($query->orderings as $order) {
            $sort[$this->field($order->field)] = $order->direction === Direction::Ascending ? 1 : -1;
        }

        return $sort;
    }
}
