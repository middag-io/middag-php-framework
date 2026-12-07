<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use Middag\Framework\Persistence\Contract\EntityTypeInterface;
use Middag\Framework\Persistence\Contract\EntityTypeRegistryInterface;
use Middag\Framework\Persistence\Entity\EntityTypeRegistry;
use Middag\Framework\Runtime\Internal\EntityTypePass;
use Middag\Framework\Tests\Runtime\Fixture\EntityTypePass\ExcludedModel;
use Middag\Framework\Tests\Runtime\Fixture\EntityTypePass\ProdOnlyModel;
use Middag\Framework\Tests\Runtime\Fixture\EntityTypePass\ServiceModel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Resource\ReflectionClassResource;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

/**
 * The entity type pass reads the discovered services and the classes kept
 * out of the container with `#[Exclude]`.
 *
 * @internal
 */
#[CoversClass(EntityTypePass::class)]
final class EntityTypePassTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/Fixture/EntityTypePass';

    #[Test]
    public function anExcludedModelIsRegisteredWithoutBecomingAService(): void
    {
        $container = $this->compile();

        self::assertSame(['excluded', 'service'], $this->keys($container));
        self::assertSame(ExcludedModel::class, $this->registry($container)->get('excluded')->getEntityClass());
        self::assertSame('Excluded', $this->registry($container)->get('excluded')->getLabel());
        self::assertFalse($container->has(ExcludedModel::class));
    }

    #[Test]
    public function aDiscoveredModelIsStillRegistered(): void
    {
        $container = $this->compile();

        self::assertSame(ServiceModel::class, $this->registry($container)->get('service')->getEntityClass());
    }

    #[Test]
    public function aClassExcludedWithoutTheAttributeStaysOut(): void
    {
        $container = $this->compile();

        self::assertFalse($this->registry($container)->has('glob'));
    }

    #[Test]
    public function anAbstractExcludedModelStaysOut(): void
    {
        self::assertFalse($this->registry($this->compile())->has('abstract'));
    }

    #[Test]
    public function anExcludedModelFollowsItsWhenAttribute(): void
    {
        self::assertFalse($this->registry($this->compile())->has('prodonly'));
        self::assertSame(ProdOnlyModel::class, $this->registry($this->compile(env: 'prod'))->get('prodonly')->getEntityClass());
    }

    #[Test]
    public function anInterfaceOrAnEnumWithTheAttributesStaysOut(): void
    {
        $registry = $this->registry($this->compile());

        self::assertFalse($registry->has('iface'));
        self::assertFalse($registry->has('enum'));
    }

    #[Test]
    public function aModelWithBothWhenAndWhenNotFailsTheCompile(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('cannot have both #[When] and #[WhenNot]');

        $this->compile(withConflicting: true);
    }

    #[Test]
    public function twoClassesWithTheSameKeyFailTheCompile(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The entity type key "service" is declared by both');

        $this->compile(withDuplicate: true);
    }

    #[Test]
    public function theExcludedModelIsTrackedForTheContainerCache(): void
    {
        $container = $this->compile();

        $tracked = array_filter(
            $container->getResources(),
            static fn (object $resource): bool => $resource instanceof ReflectionClassResource && str_contains((string) $resource, ExcludedModel::class),
        );

        self::assertNotSame([], $tracked);
    }

    /**
     * Discover the fixtures as `ServiceDiscovery` does, with
     * `GlobExcludedModel` left out by a glob and the `Duplicate` directory
     * left out unless asked for.
     */
    private function compile(bool $withDuplicate = false, string $env = 'dev', bool $withConflicting = false): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', $env);
        $container->register(EntityTypeRegistryInterface::class, EntityTypeRegistry::class)->setPublic(true);
        EntityTypePass::autoconfigure($container);
        $container->addCompilerPass(new EntityTypePass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, EntityTypePass::PRIORITY);

        $exclude = [self::FIXTURES . '/GlobExcludedModel.php'];

        if (!$withDuplicate) {
            $exclude[] = self::FIXTURES . '/Duplicate';
        }

        if (!$withConflicting) {
            $exclude[] = self::FIXTURES . '/Conflicting';
        }

        (new PhpFileLoader($container, new FileLocator(self::FIXTURES)))->registerClasses(
            (new Definition())->setAutowired(true)->setAutoconfigured(true),
            'Middag\Framework\Tests\Runtime\Fixture\EntityTypePass\\',
            self::FIXTURES . '/',
            $exclude,
        );

        $container->compile();

        return $container;
    }

    private function registry(ContainerBuilder $container): EntityTypeRegistryInterface
    {
        $registry = $container->get(EntityTypeRegistryInterface::class);
        self::assertInstanceOf(EntityTypeRegistryInterface::class, $registry);

        return $registry;
    }

    /**
     * @return list<string>
     */
    private function keys(ContainerBuilder $container): array
    {
        $keys = array_map(static fn (EntityTypeInterface $type): string => $type->getKey(), array_values($this->registry($container)->all()));
        sort($keys);

        return $keys;
    }
}
