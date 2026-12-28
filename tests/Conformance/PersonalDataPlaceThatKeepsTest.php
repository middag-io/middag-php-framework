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

use Middag\Framework\Persistence\Model;
use Middag\Framework\Privacy\Conformance\PersonalDataPlaceConformanceTestCase;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Tests\Fixtures\PersonalDataApp\Modules\Shop\OrderPlace;
use Middag\Framework\Tests\Privacy\Support\ShopTable;

/**
 * The personal data kit run against the example place of the documentation, with
 * orders that have an invoice, which it keeps with a reason.
 *
 * @internal
 */
final class PersonalDataPlaceThatKeepsTest extends PersonalDataPlaceConformanceTestCase
{
    protected function setUp(): void
    {
        ShopTable::create();
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    protected function createPlace(): PersonalDataPlaceInterface
    {
        return new OrderPlace();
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
        return ShopTable::order($person, 'invoice 1');
    }
}
