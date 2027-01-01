<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Form\Conformance\EntitySourceConformanceTestCase;
use Middag\Framework\Form\Contract\EntitySourceInterface;
use Middag\Framework\Tests\Conformance\Fixture\SearchOnlyCitySource;

/**
 * The entity source kit run against a source with no scope and many records,
 * that answers nothing to an empty search.
 *
 * @internal
 */
final class EntitySourceSearchOnlyTest extends EntitySourceConformanceTestCase
{
    protected function createSource(): EntitySourceInterface
    {
        return new SearchOnlyCitySource();
    }

    protected function scope(): array
    {
        return [];
    }

    protected function allowedValue(): int
    {
        return 1;
    }

    protected function valueOfAnotherCustomer(): int
    {
        return SearchOnlyCitySource::OF_ANOTHER_CUSTOMER;
    }

    protected function valueOfAnotherScope(): int|string|null
    {
        return null;
    }

    protected function missingValue(): int
    {
        return 99;
    }

    protected function savedValueNoLongerAllowed(): int|string|null
    {
        return null;
    }

    protected function moreThanTwentyAllowedValues(): array
    {
        return range(1, 40);
    }

    protected function searchTerm(): string
    {
        return 'City';
    }
}
