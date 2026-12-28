<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Form\Conformance\EntitySourceConformanceTestCase;
use Middag\Framework\Form\Contract\EntitySourceInterface;

/**
 * A source that ignores the scope, answers for every customer, and checks only
 * the first values of a list.
 *
 * @internal
 */
final class EntitySourceViolation extends EntitySourceConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return [
            'aValueOfAnotherCustomerIsLikeAMissingOne',
            'aValueOfAnotherScopeIsLikeAMissingOne',
            'onlyTheAllowedValuesOfAListComeBack',
            'aSavedValueNoLongerAllowedComesBackMarkedAndOnlyWhenItIsSaved',
            'aScopeKeyTheSourceDoesNotKnowIsRefusedInTheCheck',
            'aScopeKeyTheSourceDoesNotKnowIsRefusedInTheSearch',
            'theCheckHasNoLimitOfValues',
        ];
    }

    protected function createSource(): EntitySourceInterface
    {
        return new IgnoresTheScopeSource();
    }

    protected function scope(): array
    {
        return ['school' => 1];
    }

    protected function allowedValue(): int
    {
        return 10;
    }

    protected function valueOfAnotherCustomer(): int
    {
        return 30;
    }

    protected function valueOfAnotherScope(): int
    {
        return 20;
    }

    protected function missingValue(): int
    {
        return 99;
    }

    protected function savedValueNoLongerAllowed(): int
    {
        return 11;
    }

    protected function moreThanTwentyAllowedValues(): ?array
    {
        return null;
    }
}
