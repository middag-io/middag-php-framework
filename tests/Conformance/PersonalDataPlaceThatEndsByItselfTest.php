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

use Middag\Framework\Privacy\Conformance\PersonalDataPlaceConformanceTestCase;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Tests\Privacy\Fixture\ExpiringPlace;

/**
 * The personal data kit run against a place whose items are gone by themselves.
 *
 * @internal
 */
final class PersonalDataPlaceThatEndsByItselfTest extends PersonalDataPlaceConformanceTestCase
{
    private ExpiringPlace $place;

    protected function setUp(): void
    {
        $this->place = new ExpiringPlace();
    }

    protected function createPlace(): PersonalDataPlaceInterface
    {
        return $this->place;
    }

    protected function person(): int
    {
        return 7;
    }

    protected function anotherPerson(): int
    {
        return 8;
    }

    protected function personWithNoData(): int
    {
        return 9;
    }

    protected function store(int|string $person): string
    {
        return $this->place->texts[$person][] = bin2hex(random_bytes(6));
    }
}
