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
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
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

        foreach ($container->findTaggedServiceIds(self::TAG) as $id => $tags) {
            $class = $container->getDefinition($id)->getClass() ?? $id;

            if (is_a($class, EntityTypeInterface::class, true)) {
                $registry->addMethodCall('register', [new Reference($id)]);

                continue;
            }

            $key = $tags[0]['key'] ?? null;

            if (\is_string($key)) {
                $label = $tags[0]['label'] ?? null;
                $registry->addMethodCall('register', [new Definition(DefaultEntityType::class, [$key, $class, \is_string($label) ? $label : null])]);
            }
        }
    }
}
