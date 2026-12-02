<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Auth;

use Middag\Framework\Http\Auth\CapabilityReference;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Auth\DeclarationScope;
use Middag\Framework\Http\Auth\RequirementScope;
use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The checked scope of a requirement is resolved as one pair, level and
 * instance id, from the highest source that sets the level: the requirement's
 * options, then its definition's options, then the declaration scope, then the
 * default system/0. Sources that would mix are refused (null).
 *
 * @internal
 */
#[CoversClass(CapabilityRequirement::class)]
#[CoversClass(RequirementScope::class)]
final class CapabilityRequirementScopeTest extends TestCase
{
    /**
     * @param array<string, mixed>          $options
     * @param null|array<string, mixed>     $definitionOptions
     * @param null|array{0: string, 1: int} $expected
     */
    #[Test]
    #[DataProvider('cases')]
    public function resolvesTheCheckedScope(array $options, ?array $definitionOptions, ?DeclarationScope $scope, ?array $expected): void
    {
        $requirement = $definitionOptions === null
            ? new CapabilityRequirement(reference: new CapabilityReference('local/foo:view'), options: $options)
            : CapabilityRequirement::from(new ScopeTestDefinition($definitionOptions), $options);

        if ($scope instanceof DeclarationScope) {
            $requirement = $requirement->withDeclarationScope($scope);
        }

        $resolved = $requirement->scope();

        if ($expected === null) {
            self::assertNull($resolved);

            return;
        }

        self::assertEquals(new RequirementScope($expected[0], $expected[1]), $resolved);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: null|array<string, mixed>, 2: null|DeclarationScope, 3: null|array{0: string, 1: int}}>
     */
    public static function cases(): iterable
    {
        yield 'no source: the default' => [[], null, null, ['system', 0]];

        yield 'a declaration that sets nothing: the default' => [[], null, new DeclarationScope(), ['system', 0]];

        yield 'the declaration scope' => [[], null, new DeclarationScope('course', 5), ['course', 5]];

        yield 'the definition wins over the declaration scope' => [[], ['contextlevel' => 'module', 'instanceid' => 9], new DeclarationScope('course', 5), ['module', 9]];

        yield 'the options win over the definition' => [['contextlevel' => 'course', 'instanceid' => 5], ['contextlevel' => 'system'], null, ['course', 5]];

        yield 'an explicit system level takes instance 0' => [['contextlevel' => 'system'], null, new DeclarationScope('course', 5), ['system', 0]];

        yield 'an integer string instance id counts' => [['contextlevel' => 'course', 'instanceid' => '7'], null, null, ['course', 7]];

        yield 'refused: a definition level whose instance would come from the declaration' => [[], ['contextlevel' => 'course'], new DeclarationScope('module', 9), null];

        yield 'refused: a declared non-system context without an instance id' => [[], null, new DeclarationScope('course'), null];

        yield 'refused: a declared instance id without a context' => [[], null, new DeclarationScope(null, 5), null];

        yield 'refused: an option instance id over a definition level' => [['instanceid' => 5], ['contextlevel' => 'course', 'instanceid' => 3], null, null];

        yield 'refused: an option instance id over the default level' => [['instanceid' => 5], null, null, null];

        yield 'refused: an empty level' => [['contextlevel' => '', 'instanceid' => 1], null, null, null];

        yield 'refused: a level that is not a string' => [['contextlevel' => 50, 'instanceid' => 1], null, null, null];

        yield 'refused: a negative instance id' => [['contextlevel' => 'course', 'instanceid' => -1], null, null, null];

        yield 'refused: a definition instance id over the declaration level' => [[], ['instanceid' => 9], new DeclarationScope('course', 5), null];

        yield 'refused: a negative declared instance id' => [[], null, new DeclarationScope('course', -1), null];

        yield 'refused: an instance id that is not an integer' => [['contextlevel' => 'course', 'instanceid' => 'abc'], null, null, null];
    }

    #[Test]
    public function aBuiltDefinitionClassIsReadAtTheDefinitionLevel(): void
    {
        $requirement = CapabilityRequirement::from(ScopeTestDefinition::class)
            ->withDeclarationScope(new DeclarationScope('course', 5));

        self::assertEquals(
            new RequirementScope('module', 9),
            $requirement->scope(new ScopeTestDefinition(['contextlevel' => 'module', 'instanceid' => 9])),
        );
    }

    #[Test]
    public function aDefinitionClassThatIsNotBuiltLeavesTheDefinitionLevelEmpty(): void
    {
        $requirement = CapabilityRequirement::from(ScopeTestDefinition::class)
            ->withDeclarationScope(new DeclarationScope('course', 5));

        self::assertEquals(new RequirementScope('course', 5), $requirement->scope());
    }
}

/**
 * @internal
 */
final readonly class ScopeTestDefinition implements CapabilityDefinitionInterface
{
    /**
     * @param array<string, mixed> $options
     */
    public function __construct(private array $options = []) {}

    public function capabilityReference(): CapabilityReference
    {
        return new CapabilityReference('local/foo:configure');
    }

    public function capabilityOptions(): array
    {
        return $this->options;
    }
}
