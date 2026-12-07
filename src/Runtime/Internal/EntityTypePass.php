<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime\Internal;

use Middag\Framework\Persistence\Attribute\EntityType;
use Middag\Framework\Persistence\Contract\EntityTypeInterface;
use Middag\Framework\Persistence\Contract\EntityTypeRegistryInterface;
use Middag\Framework\Persistence\Entity\DefaultEntityType;
use ReflectionClass;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\DependencyInjection\Attribute\WhenNot;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Fills the entity type registry of the standalone composition from the
 * discovered classes, as the `EntityTypeRegistrar` does at runtime: a service
 * that implements {@see EntityTypeInterface} is registered as it is, and a
 * class that carries `#[EntityType]` is registered as a
 * {@see DefaultEntityType} with the attribute's key and label.
 *
 * The tag comes from autoconfiguration, so it reaches every class discovery
 * registered; the classes themselves stay private and, when nothing else
 * uses them, are removed after the registry has read them.
 *
 * A model class marked with Symfony's `#[Exclude]` is not a service, so it
 * carries no tag: discovery leaves an abstract `container.excluded`
 * definition for it, and a class among those that carries both `#[Exclude]`
 * and `#[EntityType]` is registered too. Its reflection is tracked, so the
 * cached container is rebuilt when the class changes. Abstract classes,
 * interfaces, enums and traits, classes inside a directory discovery
 * excludes, and classes whose `#[When]`/`#[WhenNot]` leave out the current
 * `kernel.environment` stay out; a class with both `#[When]` and `#[WhenNot]`
 * fails the compile, as Symfony refuses it on a service.
 * A single file excluded by name still leaves a definition, so `#[Exclude]`
 * with `#[EntityType]` registers it.
 *
 * Two `#[EntityType]` classes with the same key fail the compile.
 *
 * @internal
 */
final class EntityTypePass implements CompilerPassInterface
{
    public const string TAG = 'middag.entity_type';

    /** After `ResolveInstanceofConditionalsPass` (100), which applies the tag. */
    public const int PRIORITY = 90;

    /**
     * Tag the discovered entity types for {@see self::process()}.
     */
    public static function autoconfigure(ContainerBuilder $builder): void
    {
        $builder->registerForAutoconfiguration(EntityTypeInterface::class)->addTag(self::TAG);
        $builder->registerAttributeForAutoconfiguration(
            EntityType::class,
            static function (ChildDefinition $definition, EntityType $attribute): void {
                $definition->addTag(self::TAG, ['key' => $attribute->key, 'label' => $attribute->label]);
            },
        );
    }

    public function process(ContainerBuilder $container): void
    {
        if (!$container->has(EntityTypeRegistryInterface::class)) {
            return;
        }

        $registry = $container->findDefinition(EntityTypeRegistryInterface::class);

        /** @var array<string, string> $keys key => class */
        $keys = [];

        foreach ($container->findTaggedServiceIds(self::TAG) as $id => $tags) {
            $class = $container->getDefinition($id)->getClass() ?? $id;

            if (is_a($class, EntityTypeInterface::class, true)) {
                $registry->addMethodCall('register', [new Reference($id)]);

                continue;
            }

            $key = $tags[0]['key'] ?? null;

            if (\is_string($key)) {
                $label = $tags[0]['label'] ?? null;
                $this->registerAttributeType($registry, $keys, $key, $class, \is_string($label) ? $label : null);
            }
        }

        foreach ($container->getDefinitions() as $id => $definition) {
            if (!$definition->hasTag('container.excluded')) {
                continue;
            }

            $class = $definition->getClass() ?? $id;
            $reflection = $container->getReflectionClass($class, false);

            if (!$reflection instanceof ReflectionClass || !$this->isModelClass($reflection) || $reflection->getAttributes(Exclude::class) === []) {
                continue;
            }

            if (!$this->activeIn($container, $reflection)) {
                continue;
            }

            $attributes = $reflection->getAttributes(EntityType::class);

            if ($attributes === []) {
                continue;
            }

            $attribute = $attributes[0]->newInstance();
            $this->registerAttributeType($registry, $keys, $attribute->key, $reflection->getName(), $attribute->label);
        }
    }

    /**
     * @param array<string, string> $keys key => class of the types registered so far
     *
     * @throws LogicException when another class already declared the key
     */
    private function registerAttributeType(Definition $registry, array &$keys, string $key, string $class, ?string $label): void
    {
        if (isset($keys[$key]) && $keys[$key] !== $class) {
            throw new LogicException(\sprintf('The entity type key "%s" is declared by both "%s" and "%s".', $key, $keys[$key], $class));
        }

        if (isset($keys[$key])) {
            return;
        }

        $keys[$key] = $class;
        $registry->addMethodCall('register', [new Definition(DefaultEntityType::class, [$key, $class, $label])]);
    }

    /**
     * Whether the class can be a model: a concrete class, never an interface,
     * an enum, a trait or an abstract class.
     *
     * @param ReflectionClass<object> $reflection
     */
    private function isModelClass(ReflectionClass $reflection): bool
    {
        return !$reflection->isInterface() && !$reflection->isEnum() && !$reflection->isTrait() && !$reflection->isAbstract();
    }

    /**
     * Whether the class is active in the composition's `kernel.environment`,
     * the value discovery reads too: the standalone composition refuses a
     * process environment that disagrees with it (FW-025).
     *
     * @param ReflectionClass<object> $reflection
     *
     * @throws LogicException when the class carries both `#[When]` and `#[WhenNot]`, as Symfony refuses on a service
     */
    private function activeIn(ContainerBuilder $container, ReflectionClass $reflection): bool
    {
        $when = $reflection->getAttributes(When::class);

        if ($when !== [] && $reflection->getAttributes(WhenNot::class) !== []) {
            throw new LogicException(\sprintf('The "%s" class cannot have both #[When] and #[WhenNot] attributes.', $reflection->getName()));
        }

        if (!$container->hasParameter('kernel.environment')) {
            return true;
        }

        $env = $container->getParameter('kernel.environment');

        if ($when !== [] && !\in_array($env, array_map(static fn ($a): string => $a->newInstance()->env, $when), true)) {
            return false;
        }

        foreach ($reflection->getAttributes(WhenNot::class) as $attribute) {
            if ($attribute->newInstance()->env === $env) {
                return false;
            }
        }

        return true;
    }
}
