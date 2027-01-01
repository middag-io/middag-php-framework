<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form\Conformance;

use InvalidArgumentException;
use Middag\Framework\Form\ChoiceContext;
use Middag\Framework\Form\Contract\EntitySourceInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The entity source conformance kit (FW-024): whoever writes a source of
 * options extends this class once for each one, and gives it examples.
 *
 * - `createSource()` returns the source, with the person who asks already set.
 * - `scope()` is the scope a field of this source declares; empty for a source
 *   that takes none.
 * - `allowedValue()`, `valueOfAnotherCustomer()` and `missingValue()` are ids: one
 *   the person may choose in that scope, one of another customer, and one that
 *   no record has.
 * - `valueOfAnotherScope()` is an id the person may choose elsewhere, but not in
 *   that scope. It is null only for a source that takes no scope.
 * - `savedValueNoLongerAllowed()` is an id that may not be chosen any more and
 *   whose name the person may still read, or null when the source has no such
 *   case.
 * - `moreThanTwentyAllowedValues()` are ids the person may choose in that scope,
 *   more than a page of the search holds. It is null only for a source that
 *   never has so many.
 * - `searchTerm()` is the text that finds a value that may be chosen. Override it
 *   for a source that answers nothing to an empty search.
 *
 * @api
 */
abstract class EntitySourceConformanceTestCase extends TestCase
{
    #[Test]
    final public function anAllowedValueComesBackAllowedAsAnIdAndAsText(): void
    {
        foreach ([$this->allowedValue(), (string) $this->allowedValue()] as $value) {
            $option = $this->onlyOption($this->createSource()->choosable($this->context(), [$value]));

            $this->assertSame((string) $this->allowedValue(), $this->text($option['value']));
            $this->assertTrue($option['allowed']);
            $this->assertNotSame('', $option['label']);
        }
    }

    #[Test]
    final public function aMissingValueDoesNotComeBack(): void
    {
        $this->assertSame([], $this->createSource()->choosable($this->context(), [$this->missingValue()]));
        $this->assertSame([], $this->createSource()->choosable($this->context(), []));
    }

    #[Test]
    final public function aValueOfAnotherCustomerIsLikeAMissingOne(): void
    {
        $value = $this->valueOfAnotherCustomer();

        $this->assertSame([], $this->createSource()->choosable($this->context(), [$value]));
        $this->assertSame([], $this->allowed([$value], [$value]), 'A saved value of another customer is not allowed.');
    }

    #[Test]
    final public function aValueOfAnotherScopeIsLikeAMissingOne(): void
    {
        $value = $this->valueOfAnotherScope();

        if ($value === null) {
            $this->assertSame([], $this->scope(), 'A source that takes a scope gives a value of another one.');

            return;
        }

        $this->assertSame([], $this->createSource()->choosable($this->context(), [$value]));
        $this->assertSame([], $this->allowed([$value], [$value]), 'A saved value of another scope is not allowed.');
    }

    #[Test]
    final public function onlyTheAllowedValuesOfAListComeBack(): void
    {
        $values = [$this->missingValue(), $this->allowedValue(), $this->valueOfAnotherCustomer()];

        if ($this->valueOfAnotherScope() !== null) {
            $values[] = $this->valueOfAnotherScope();
        }

        $options = $this->createSource()->choosable($this->context(), $values);

        $this->assertSame([(string) $this->allowedValue()], array_values(array_map(fn (array $option): string => $this->text($option['value']), $options)));
    }

    #[Test]
    final public function aSavedValueNoLongerAllowedComesBackMarkedAndOnlyWhenItIsSaved(): void
    {
        $value = $this->savedValueNoLongerAllowed();

        if ($value === null) {
            $this->assertSame([], $this->allowed([$this->missingValue()], [$this->missingValue()]), 'A saved value that has no record is not allowed.');

            return;
        }

        $this->assertSame([], $this->createSource()->choosable($this->context(), [$value]));

        $option = $this->onlyOption($this->createSource()->choosable($this->context([$value]), [$value]));

        $this->assertSame((string) $value, $this->text($option['value']));
        $this->assertFalse($option['allowed']);
        $this->assertNotSame('', $option['label']);
    }

    #[Test]
    final public function aScopeKeyTheSourceDoesNotKnowIsRefusedInTheCheck(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createSource()->choosable($this->contextWithAnUnknownKey(), [$this->allowedValue()]);
    }

    #[Test]
    final public function aScopeKeyTheSourceDoesNotKnowIsRefusedInTheSearch(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createSource()->resolve($this->contextWithAnUnknownKey());
    }

    #[Test]
    final public function theSearchGivesOnlyWhatMayBeChosenAndFollowsTheLimit(): void
    {
        $term = $this->searchTerm();
        $options = $this->createSource()->resolve($this->context(), $term, 20);
        $values = array_values(array_map(fn (array $option): string => $this->text($option['value']), $options));

        $this->assertNotSame([], $values, 'The search gives options: at least one value may be chosen. A source that answers nothing to an empty search overrides searchTerm().');
        $this->assertLessThanOrEqual(20, count($values));
        $this->assertEqualsCanonicalizing($values, $this->allowed($values));
        $this->assertCount(1, $this->createSource()->resolve($this->context(), $term, 1));
    }

    /**
     * The limit of 20 is of the search. A check that stops there tells the person
     * that what they chose may not be chosen.
     */
    #[Test]
    final public function theCheckHasNoLimitOfValues(): void
    {
        $values = [...array_fill(0, 25, $this->missingValue()), $this->allowedValue()];

        $this->assertSame([(string) $this->allowedValue()], $this->allowed($values), 'The last value of a long list is checked too.');

        $many = $this->moreThanTwentyAllowedValues();

        if ($many === null) {
            return;
        }

        $many = array_map(strval(...), $many);
        $this->assertGreaterThan(20, count(array_unique($many)), 'moreThanTwentyAllowedValues() gives at least 21 different ids.');
        $this->assertEqualsCanonicalizing($many, $this->allowed($many), 'Every value of a long list comes back.');
    }

    /**
     * The source, with the person who asks already set.
     */
    abstract protected function createSource(): EntitySourceInterface;

    /**
     * The scope a field of this source declares; empty when it takes none.
     *
     * @return array<string, int|string>
     */
    abstract protected function scope(): array;

    /**
     * An id the person may choose in the scope.
     */
    abstract protected function allowedValue(): int|string;

    /**
     * An id of a record of another customer.
     */
    abstract protected function valueOfAnotherCustomer(): int|string;

    /**
     * An id the person may choose elsewhere, but not in the scope; null only
     * for a source that takes no scope.
     */
    abstract protected function valueOfAnotherScope(): int|string|null;

    /**
     * An id that no record has.
     */
    abstract protected function missingValue(): int|string;

    /**
     * An id that may not be chosen any more and whose name the person may still
     * read; null when the source has no such case.
     */
    abstract protected function savedValueNoLongerAllowed(): int|string|null;

    /**
     * At least 21 different ids the person may choose in the scope; null only
     * for a source that never has so many.
     *
     * @return null|list<int|string>
     */
    abstract protected function moreThanTwentyAllowedValues(): ?array;

    /**
     * The text of a search that finds a value that may be chosen.
     */
    protected function searchTerm(): string
    {
        return '';
    }

    /**
     * @param list<int|string> $saved
     */
    private function context(array $saved = []): ChoiceContext
    {
        return new ChoiceContext('kit_field', $this->scope(), $saved);
    }

    private function contextWithAnUnknownKey(): ChoiceContext
    {
        return new ChoiceContext('kit_field', [...$this->scope(), 'kit_unknown_' . bin2hex(random_bytes(4)) => 1]);
    }

    /**
     * @param array<int, array{value: mixed, label: string, allowed: bool}> $options
     *
     * @return array{value: mixed, label: string, allowed: bool}
     */
    private function onlyOption(array $options): array
    {
        $this->assertCount(1, $options, 'One value was asked, and one option comes back.');

        return array_values($options)[0] ?? $this->fail('No option came back.');
    }

    /**
     * The values that come back allowed, as text.
     *
     * @param list<int|string> $values
     * @param list<int|string> $saved
     *
     * @return list<string>
     */
    private function allowed(array $values, array $saved = []): array
    {
        $options = array_filter(
            $this->createSource()->choosable($this->context($saved), $values),
            static fn (array $option): bool => $option['allowed'],
        );

        return array_values(array_map(fn (array $option): string => $this->text($option['value']), $options));
    }

    private function text(mixed $value): string
    {
        $this->assertTrue(is_int($value) || is_string($value), 'The value of an option is an id.');

        return (string) $value;
    }
}
