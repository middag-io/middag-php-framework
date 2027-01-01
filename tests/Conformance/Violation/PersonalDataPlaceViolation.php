<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Privacy\Conformance\PersonalDataPlaceConformanceTestCase;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;

/**
 * A place that ignores who the person is.
 *
 * @internal
 */
final class PersonalDataPlaceViolation extends PersonalDataPlaceConformanceTestCase implements ViolatesTheKit
{
    private ForgetsThePersonPlace $place;

    protected function setUp(): void
    {
        $this->place = new ForgetsThePersonPlace();
    }

    public static function brokenClauses(): array
    {
        return [
            'theNameIsACode',
            'theExportBringsThePersonAndNobodyElse',
            'eachItemHasNamedFieldsWithPlainValues',
            'aPersonWithNoDataHasNothingToExportAndNothingToErase',
            'whatIsStillInTheExportAfterAnErasureIsSaidToBeKept',
            'erasingAgainFindsNothingAndDoesNotFail',
            'erasingOnePersonLeavesTheOthers',
        ];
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
        return $this->place->add();
    }
}
