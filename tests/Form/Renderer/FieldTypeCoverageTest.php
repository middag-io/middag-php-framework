<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form\Renderer;

use Middag\Framework\Form\Field\GenericField;
use Middag\Framework\Form\Renderer\InertiaFieldMapper;
use Middag\Framework\Form\Validation\ServerConstraints;
use Middag\Ui\Schema\SchemaRegistry;
use Middag\Ui\Shared\Enum\FieldType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every case of the ui `FieldType` enum has a wire mapping, so the closed
 * vocabulary cannot outgrow the renderer: the mapper names the component by
 * the case value, the ui schema lists that value, and the server has a typed
 * constraint decision for it.
 *
 * @internal
 */
#[CoversClass(InertiaFieldMapper::class)]
#[CoversClass(ServerConstraints::class)]
final class FieldTypeCoverageTest extends TestCase
{
    #[Test]
    #[DataProvider('fieldTypes')]
    public function everyFieldTypeMapsToItsOwnComponent(FieldType $type): void
    {
        $node = (new InertiaFieldMapper())->map((new GenericField('f', $type))->toDefinition());

        self::assertSame('f', $node['key']);
        self::assertSame($type->value, $node['component']);
        self::assertArrayHasKey('label', $node['props']);
        self::assertSame(
            [],
            array_filter(array_keys($node['props']), static fn (string $key): bool => $key !== strtolower($key) && !preg_match('/^[a-z][A-Za-z0-9]*$/', $key)),
        );
    }

    #[Test]
    #[DataProvider('fieldTypes')]
    #[DoesNotPerformAssertions]
    public function everyFieldTypeHasAServerSideDecision(FieldType $type): void
    {
        // The match in typeConstraints() has no default: a new case fails there.
        ServerConstraints::typeConstraints($type);
    }

    /**
     * @return iterable<string, array{FieldType}>
     */
    public static function fieldTypes(): iterable
    {
        foreach (FieldType::cases() as $type) {
            yield $type->value => [$type];
        }
    }

    #[Test]
    public function theSchemaVocabularyIsTheEnumAndNothingElse(): void
    {
        $declared = SchemaRegistry::defs()['FieldType']['enum'] ?? null;
        self::assertIsArray($declared);

        $cases = array_map(static fn (FieldType $type): string => $type->value, FieldType::cases());
        sort($declared);
        sort($cases);

        self::assertSame($declared, $cases);
    }
}
