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
use Middag\Framework\Tests\Privacy\Support\MessageStore;

/**
 * The personal data kit against the messages that failed, each about the person.
 *
 * @internal
 */
final class PersonalDataPlaceOfMessagesTest extends PersonalDataPlaceConformanceTestCase
{
    private MessageStore $store;

    protected function setUp(): void
    {
        $this->store = new MessageStore();
    }

    protected function createPlace(): PersonalDataPlaceInterface
    {
        return $this->store->place();
    }

    protected function person(): int
    {
        return 1007;
    }

    protected function anotherPerson(): int
    {
        return 1008;
    }

    protected function personWithNoData(): int
    {
        return 1009;
    }

    protected function store(int|string $person): string
    {
        return $this->store->put($person, sender: 3);
    }
}
