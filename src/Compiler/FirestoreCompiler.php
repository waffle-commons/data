<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Compiler;

use InvalidArgumentException;
use Waffle\Commons\Contracts\Data\Enum\Operator;
use Waffle\Commons\Contracts\Data\Query\ComparisonInterface;
use Waffle\Commons\Contracts\Data\Query\QueryInterface;

/**
 * Compiles an SQR {@see QueryInterface} into a {@see CompiledFirestoreQuery} bound to an
 * isolated {@see FirestoreScope}.
 *
 * Firestore is a document store, not a relational engine. Following the
 * persistence design, this compiler keeps the *server-side* query trivial — only
 * equality filters are pushed down — and defers everything Firestore handles
 * poorly (range operators, set membership, ordering) to in-memory processing.
 * Whenever such a clause is present, {@see CompiledFirestoreQuery::$requiresInMemoryFilter}
 * is raised so the repository knows to fetch-simple-then-filter.
 *
 * The query's own `from()` source is ignored: the collection is fixed by the
 * caller-supplied scope, which is the mechanism that prevents root-collection or
 * cross-tenant access.
 */
final class FirestoreCompiler
{
    /**
     * @throws InvalidArgumentException When a null operand comes with an operator other than = and <> (D-094).
     */
    public function compile(QueryInterface $query, FirestoreScope $scope): CompiledFirestoreQuery
    {
        $filters = [];
        $requiresInMemory = false;

        foreach ($query->criteria as $comparison) {
            // Firestore tests for null with == and !=; a null operand with any other operator is refused (D-094).
            NullOperand::check($comparison);
            if ($this->isServerSafe($comparison)) {
                $filters[] = $this->serverFilter($comparison);

                continue;
            }

            // Range / set / pattern predicates are applied in memory.
            $requiresInMemory = true;
        }

        // Firestore compound ordering is intentionally avoided; any ordering is
        // an in-memory concern.
        $orderings = $this->orderings($query);
        if ($orderings !== []) {
            $requiresInMemory = true;
        }

        return new CompiledFirestoreQuery($scope->path, $filters, $orderings, $query->limit, $requiresInMemory);
    }

    /**
     * A predicate is server-safe only when it is a single-value equality test.
     */
    private function isServerSafe(ComparisonInterface $comparison): bool
    {
        return $comparison->operator === Operator::Equal;
    }

    /**
     * @return array{field: string, op: string, value: int|float|string|bool|null}
     */
    private function serverFilter(ComparisonInterface $comparison): array
    {
        // Equality carries exactly one value (Criteria::eq); fall back to null
        // for a hand-built Comparison so a missing index can never surface.
        return [
            'field' => $comparison->field,
            'op' => 'EQUAL',
            'value' => $comparison->values[0] ?? null,
        ];
    }

    /**
     * @return list<array{field: string, direction: string}>
     */
    private function orderings(QueryInterface $query): array
    {
        $orderings = [];
        foreach ($query->orderings as $order) {
            $orderings[] = ['field' => $order->field, 'direction' => $order->direction->value];
        }

        return $orderings;
    }
}
