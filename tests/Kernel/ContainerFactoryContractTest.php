<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel;

use Middag\Framework\Kernel\ContainerFactory;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionNamedType;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The container seams promise Symfony's ContainerInterface, not the builder,
 * so a later release can hand out a dumped container. Services stay public.
 *
 * @internal
 */
#[CoversClass(ContainerFactory::class)]
final class ContainerFactoryContractTest extends TestCase
{
    protected function tearDown(): void
    {
        // build() binds the default Model slot and the default facade slot;
        // leave both empty for the next test.
        Model::unsetEventDispatcher();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
    }

    #[Test]
    public function buildAndGetContainerDeclareSymfonysContainerInterface(): void
    {
        foreach (['build', 'getContainer'] as $method) {
            $type = (new ReflectionMethod(ContainerFactory::class, $method))->getReturnType();

            self::assertInstanceOf(ReflectionNamedType::class, $type);
            self::assertSame(ContainerInterface::class, $type->getName(), $method . '() return type');
        }
    }

    #[Test]
    public function aServiceRegisteredInConfigureIsPublicOnTheBuiltContainer(): void
    {
        $factory = new ContainerFactory();

        $container = $factory->build(new class implements BootstrapInterface {
            public function configure(ContainerBuilder $builder): void
            {
                $builder->register('demo.public', stdClass::class)->setPublic(true);
            }

            public function platform(): string
            {
                return 'standalone';
            }

            public function getProjectRoot(): string
            {
                return '';
            }

            /** @return array<string, mixed> */
            public function getOptions(): array
            {
                return [];
            }
        });

        self::assertTrue($container->has('demo.public'));
        self::assertInstanceOf(stdClass::class, $container->get('demo.public'));
        self::assertSame($container, $factory->getContainer());
    }
}
