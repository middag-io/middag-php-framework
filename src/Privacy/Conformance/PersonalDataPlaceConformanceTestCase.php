<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Privacy\Conformance;

use Middag\Framework\Filesystem\Contract\OpenFileInterface;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The conformance kit of a place of personal data (FW-024, FW-027): whoever
 * writes a place extends this class once for each one.
 *
 * - `createPlace()` returns the place, over a store that `setUp()` prepared.
 * - `person()` and `anotherPerson()` are the ids of two people that the place
 *   can hold and that have nothing in it yet; `personWithNoData()` is a third
 *   one, for whom the kit stores nothing.
 * - `store()` puts one more item of a person in the place, and returns a value
 *   that a field of this item has in the export and nothing else has, such as a
 *   random text.
 *
 * A place that keeps some things, or leaves some to end by themselves, runs the
 * kit once for each kind: with an item that it erases, and with one that stays.
 *
 * @api
 */
abstract class PersonalDataPlaceConformanceTestCase extends TestCase
{
    #[Test]
    final public function theNameIsACode(): void
    {
        $this->assertMatchesRegularExpression('/^[a-z][a-z0-9._-]*$/D', $this->createPlace()::name());
    }

    #[Test]
    final public function theExportBringsThePersonAndNobodyElse(): void
    {
        $place = $this->createPlace();
        $mine = [$this->store($this->person()), $this->store($this->person())];
        $other = $this->store($this->anotherPerson());

        $values = $this->valuesOf($place, $this->person());

        foreach ($mine as $value) {
            $this->assertContains((string) $value, $values, 'The export has every item of the person.');
        }

        $this->assertNotContains((string) $other, $values, 'The export has something of another person.');
        $this->assertContains((string) $other, $this->valuesOf($place, $this->anotherPerson()));
    }

    #[Test]
    final public function theExportComesInTheSameOrderEachTime(): void
    {
        $place = $this->createPlace();

        for ($i = 0; $i < 3; ++$i) {
            $this->store($this->person());
        }

        $this->assertSame($this->valuesOf($place, $this->person()), $this->valuesOf($place, $this->person()));
    }

    #[Test]
    final public function eachItemHasNamedFieldsWithPlainValues(): void
    {
        $place = $this->createPlace();
        $this->store($this->person());
        $items = 0;

        foreach ($place->export($this->person()) as $item) {
            ++$items;
            $this->assertNotSame([], $item, 'An item has at least one field.');
            $this->assertSame([], array_filter(array_keys($item), is_int(...)), 'Each field of an item has a name.');
            $this->plainValues($item);
        }

        $this->assertGreaterThan(0, $items);
    }

    #[Test]
    final public function aPersonWithNoDataHasNothingToExportAndNothingToErase(): void
    {
        $place = $this->createPlace();
        $this->store($this->anotherPerson());

        $this->assertSame([], $this->valuesOf($place, $this->personWithNoData()));

        $erasure = $place->erase($this->personWithNoData());

        $this->assertTrue($erasure->nothingToErase());
        $this->assertSame([], $erasure->kept);
        $this->assertSame([], $erasure->expiring);
    }

    #[Test]
    final public function whatIsStillInTheExportAfterAnErasureIsSaidToBeKept(): void
    {
        $place = $this->createPlace();
        $this->store($this->person());

        $erasure = $place->erase($this->person());

        $this->assertGreaterThan(0, $erasure->erased + $erasure->anonymized + $erasure->detached + array_sum($erasure->kept) + array_sum($erasure->expiring), 'There was one item, and the answer says nothing about it.');

        if ($erasure->kept === [] && $erasure->expiring === []) {
            $this->assertSame([], $this->valuesOf($place, $this->person()), 'The answer keeps nothing, and the export still has the person.');
        }
    }

    #[Test]
    final public function erasingAgainFindsNothingAndDoesNotFail(): void
    {
        $place = $this->createPlace();
        $this->store($this->person());

        $first = $place->erase($this->person());
        $second = $place->erase($this->person());

        $this->assertTrue($second->nothingToErase(), 'The first call left nothing to erase.');
        $this->assertSame($first->kept, $second->kept, 'What is kept is the same each time.');
        $this->assertSame($first->expiring, $second->expiring, 'What ends by itself is the same each time.');
    }

    #[Test]
    final public function erasingOnePersonLeavesTheOthers(): void
    {
        $place = $this->createPlace();
        $this->store($this->person());
        $this->store($this->anotherPerson());
        $before = $this->valuesOf($place, $this->anotherPerson());

        $place->erase($this->person());

        $this->assertNotSame([], $before);
        $this->assertSame($before, $this->valuesOf($place, $this->anotherPerson()));
    }

    /**
     * The place, over the store that `store()` writes to.
     */
    abstract protected function createPlace(): PersonalDataPlaceInterface;

    /**
     * The id of a person that has nothing in the place yet.
     */
    abstract protected function person(): int|string;

    /**
     * The id of a second person that has nothing in the place yet.
     */
    abstract protected function anotherPerson(): int|string;

    /**
     * The id of a third person, for whom the kit stores nothing.
     */
    abstract protected function personWithNoData(): int|string;

    /**
     * Put one more item of the person in the place, and return a value that only
     * this item has in the export.
     */
    abstract protected function store(int|string $person): int|string;

    /**
     * Every value of the export of a person, in order, as text.
     *
     * @return list<string>
     */
    private function valuesOf(PersonalDataPlaceInterface $place, int|string $person): array
    {
        $values = [];

        foreach ($place->export($person) as $item) {
            $values = [...$values, ...$this->plainValues($item)];
        }

        return $values;
    }

    /**
     * The values of an item, as text. An open file counts by its size.
     *
     * @param array<mixed> $fields
     *
     * @return list<string>
     */
    private function plainValues(array $fields): array
    {
        $values = [];

        foreach ($fields as $name => $value) {
            if (is_array($value)) {
                $values = [...$values, ...$this->plainValues($value)];
            } elseif ($value instanceof OpenFileInterface) {
                $values[] = 'file of ' . $value->size();
                $value->close();
            } else {
                $this->assertTrue($value === null || is_scalar($value), sprintf('The field "%s" is a %s, and not a plain value or an open file.', $name, get_debug_type($value)));
                $values[] = is_scalar($value) ? (string) $value : '';
            }
        }

        return $values;
    }
}
