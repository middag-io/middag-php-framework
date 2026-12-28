<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Form\Conformance\EntitySourceConformanceTestCase;
use Middag\Framework\Form\Contract\EntitySourceInterface;
use Middag\Framework\Tests\Form\Fixture\StudentSource;

/**
 * The entity source kit run against a fixture: the framework ships no source,
 * because only who has the data knows who may choose.
 *
 * @internal
 */
final class EntitySourceDefaultsTest extends EntitySourceConformanceTestCase
{
    protected function createSource(): EntitySourceInterface
    {
        return new StudentSource();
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
