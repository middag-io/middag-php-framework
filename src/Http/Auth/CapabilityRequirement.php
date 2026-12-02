<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Auth;

use InvalidArgumentException;
use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;

/**
 * Rich capability requirement carried by #[Auth] until a host adapter resolves it.
 *
 * Three sources describe where a requirement is checked, kept apart:
 *
 * - `options`: only what the requirement itself states;
 * - the definition's `capabilityOptions()`: what its capability definition
 *   states, read from the definition object, or from the definition an adapter
 *   built from `definitionClass`;
 * - {@see self::declarationScope()}: the scope of the #[Auth] declaration that
 *   brought the requirement. Only the kernel's join of #[Auth] declarations
 *   sets it; the constructor does not take it, so a requirement cannot claim a
 *   scope.
 *
 * Adapters resolve the scope to check with {@see self::scope()}, which applies
 * one rule for every host. The scope keys in `options` and in a definition's
 * options are `contextlevel` and `instanceid`.
 *
 * @api
 */
final class CapabilityRequirement
{
    private const string LEVEL = 'contextlevel';

    private const string INSTANCE = 'instanceid';

    private const string DEFAULT_LEVEL = 'system';

    /** Set only by the kernel's join, through {@see self::withDeclarationScope()}. */
    private ?DeclarationScope $declarationScope = null;

    /**
     * @param null|class-string<CapabilityDefinitionInterface> $definitionClass
     * @param array<string, mixed>                             $options         what the requirement itself states
     */
    public function __construct(
        public readonly ?CapabilityReference $reference = null,
        public readonly ?string $definitionClass = null,
        public readonly ?CapabilityDefinitionInterface $definition = null,
        public readonly array $options = [],
    ) {
        if (!$this->reference instanceof CapabilityReference && $this->definitionClass === null && !$this->definition instanceof CapabilityDefinitionInterface) {
            throw new InvalidArgumentException('CapabilityRequirement requires a reference, definition class, or definition object.');
        }
    }

    /**
     * A requirement keeps its declaration scope; options passed here are added
     * to the ones it states.
     *
     * @param CapabilityDefinitionInterface|CapabilityReference|class-string<CapabilityDefinitionInterface>|self|string $capability
     * @param array<string, mixed>                                                                                      $options
     */
    public static function from(
        CapabilityDefinitionInterface|CapabilityReference|self|string $capability,
        array $options = [],
    ): self {
        if ($capability instanceof self) {
            return $options === [] ? $capability : $capability->withOptions($options);
        }

        if ($capability instanceof CapabilityReference) {
            return new self(reference: $capability, options: $options);
        }

        if ($capability instanceof CapabilityDefinitionInterface) {
            // The definition keeps its own options: they are read at the
            // definition level, not merged into what the requirement states.
            return new self(
                reference: $capability->capabilityReference(),
                definition: $capability,
                options: $options,
            );
        }

        if (is_a($capability, CapabilityDefinitionInterface::class, true)) {
            return new self(definitionClass: $capability, options: $options);
        }

        return new self(reference: new CapabilityReference($capability), options: $options);
    }

    /**
     * @param iterable<CapabilityDefinitionInterface|CapabilityReference|class-string<CapabilityDefinitionInterface>|self|string> $capabilities
     *
     * @return list<self>
     */
    public static function listFrom(iterable $capabilities): array
    {
        $requirements = [];

        foreach ($capabilities as $capability) {
            $requirements[] = self::from($capability);
        }

        return $requirements;
    }

    public function key(): ?string
    {
        return $this->reference?->key;
    }

    /**
     * The scope of the #[Auth] declaration that brought this requirement, as
     * the kernel's join set it; null outside the join.
     */
    public function declarationScope(): ?DeclarationScope
    {
        return $this->declarationScope;
    }

    /**
     * The scope to check this requirement in, or null when it must be denied.
     *
     * Sources, from highest to lowest: the requirement's options, the
     * definition's options, the declaration scope, the default `system`/0.
     * Level and instance id are one pair, taken from the highest source that
     * sets a level. That source must also set the instance id, unless the
     * level is `system` (instance 0). A source above it that sets an instance
     * id without a level, a level that is not a non-empty string, or an
     * instance id that is not a non-negative integer, is a refusal (null).
     * The adapter denies a refused requirement and never falls back to another
     * scope.
     *
     * @param null|CapabilityDefinitionInterface $definition the definition an adapter built from
     *                                                       `definitionClass`; defaults to the
     *                                                       definition object
     */
    public function scope(?CapabilityDefinitionInterface $definition = null): ?RequirementScope
    {
        $definition ??= $this->definition;

        $sources = [$this->options, $definition?->capabilityOptions() ?? []];

        if ($this->declarationScope instanceof DeclarationScope) {
            $sources[] = array_filter(
                [self::LEVEL => $this->declarationScope->context, self::INSTANCE => $this->declarationScope->instanceId],
                static fn (mixed $value): bool => $value !== null,
            );
        }

        foreach ($sources as $source) {
            if (array_key_exists(self::LEVEL, $source)) {
                return $this->pair($source);
            }

            if (array_key_exists(self::INSTANCE, $source)) {
                // An instance id without a level, above the source the level
                // would come from: the two would come from different sources.
                return null;
            }
        }

        return new RequirementScope(self::DEFAULT_LEVEL, 0);
    }

    /**
     * Set by the kernel's join of #[Auth] declarations: the same requirement
     * under the scope of the declaration that brought it, replacing any scope
     * it had.
     *
     * @internal
     */
    public function withDeclarationScope(DeclarationScope $scope): self
    {
        $copy = clone $this;
        $copy->declarationScope = $scope;

        return $copy;
    }

    /**
     * @param array<string, mixed> $source a source that sets the level
     */
    private function pair(array $source): ?RequirementScope
    {
        $level = $source[self::LEVEL];

        if (!is_string($level) || $level === '') {
            return null;
        }

        if (!array_key_exists(self::INSTANCE, $source)) {
            return $level === self::DEFAULT_LEVEL ? new RequirementScope($level, 0) : null;
        }

        $instance = $source[self::INSTANCE];

        if (is_string($instance)) {
            $instance = filter_var($instance, FILTER_VALIDATE_INT);
        }

        if (!is_int($instance) || $instance < 0) {
            return null;
        }

        return new RequirementScope($level, $instance);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function withOptions(array $options): self
    {
        $copy = new self(
            reference: $this->reference,
            definitionClass: $this->definitionClass,
            definition: $this->definition,
            options: array_replace($this->options, $options),
        );
        $copy->declarationScope = $this->declarationScope;

        return $copy;
    }
}
