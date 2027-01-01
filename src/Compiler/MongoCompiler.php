<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Compiler;

use InvalidArgumentException;
use Waffle\Commons\Contracts\Data\Enum\Direction;
use Waffle\Commons\Contracts\Data\Enum\Operator;
use Waffle\Commons\Contracts\Data\Query\ComparisonInterface;
use Waffle\Commons\Contracts\Data\Query\QueryInterface;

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
 * Every collection and field name passes {@see MongoName}'s allow-list before it
 * becomes a BSON key or a namespace, and a `LIKE` pattern is bounded by
 * {@see MongoLikePattern}.
 */
final class MongoCompiler
{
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
            MongoName::collection($collection),
            $this->filter($query),
            new MongoFindOptions($this->projection($query), $this->sort($query), $query->limit, $query->offset),
        );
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
            // MongoDB tests for null with $eq and $ne; a null operand with any other operator is refused (D-094).
            NullOperand::check($comparison);
            // Merge every predicate on a field into one operator document so
            // `gt` AND `lt` on the same field coexist instead of overwriting.
            $field = MongoName::field($comparison->field);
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
            return MongoLikePattern::toRegex((string) ($comparison->values[0] ?? null));
        }

        if ($comparison->operator->isSetOperator()) {
            // $in / $nin take the full value list, which Mongo binds as-is.
            return $comparison->values;
        }

        // Scalar operators carry a single operand.
        return $comparison->values[0] ?? null;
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
            $projection[MongoName::field($field)] = 1;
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
            $sort[MongoName::field($order->field)] = $order->direction === Direction::Ascending ? 1 : -1;
        }

        return $sort;
    }
}
