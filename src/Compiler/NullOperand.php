<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Compiler;

use InvalidArgumentException;
use Waffle\Commons\Contracts\Data\Enum\Operator;
use Waffle\Commons\Contracts\Data\Query\ComparisonInterface;

use function in_array;
use function sprintf;

/**
 * The null-operand rule of {@see ComparisonInterface::$values} (D-094), which every compiler and the in-memory
 * evaluator apply: a null operand is valid only with Equal and NotEqual, where it means IS NULL and IS NOT NULL; it
 * is rejected with any other operator, and on a backend without null tests.
 *
 * @internal
 */
final class NullOperand
{
    /**
     * For a backend that tests for null natively: a null operand passes with Equal and NotEqual only.
     *
     * @throws InvalidArgumentException When a null operand comes with any other operator.
     */
    public static function check(ComparisonInterface $comparison): void
    {
        if (!in_array(null, $comparison->values, true)) {
            return;
        }

        if ($comparison->operator === Operator::Equal || $comparison->operator === Operator::NotEqual) {
            return;
        }

        throw new InvalidArgumentException(sprintf(
            'A null operand on "%s" is valid only with = or <> (IS NULL, IS NOT NULL), not with %s.',
            $comparison->field,
            $comparison->operator->value,
        ));
    }

    /**
     * Whether the comparison is a null test: Equal or NotEqual with a null operand.
     *
     * @throws InvalidArgumentException When a null operand comes with any other operator.
     */
    public static function isNullTest(ComparisonInterface $comparison): bool
    {
        self::check($comparison);

        return in_array(null, $comparison->values, true);
    }

    /**
     * For a backend without null tests: any null operand is rejected.
     *
     * @throws InvalidArgumentException When the comparison carries a null operand.
     */
    public static function reject(ComparisonInterface $comparison): void
    {
        if (!in_array(null, $comparison->values, true)) {
            return;
        }

        throw new InvalidArgumentException(sprintf(
            'A null operand on "%s" cannot be compiled: this backend has no null tests.',
            $comparison->field,
        ));
    }
}
