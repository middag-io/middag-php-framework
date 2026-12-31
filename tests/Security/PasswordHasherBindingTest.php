<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Security;

use Closure;
use LogicException;
use Middag\Framework\Kernel\Container\OnePasswordHasherPass;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Security\UnicodePasswordHasher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\PasswordHasher\Hasher\PlaintextPasswordHasher;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * FW-023: the hasher port is Symfony's interface, and there is one hasher in a container.
 *
 * @internal
 */
#[CoversClass(OnePasswordHasherPass::class)]
#[CoversClass(FrameworkDefaults::class)]
final class PasswordHasherBindingTest extends TestCase
{
    #[Test]
    public function theClassAndTheInterfaceGiveTheSameObject(): void
    {
        $container = $this->container();

        self::assertInstanceOf(UnicodePasswordHasher::class, $container->get(PasswordHasherInterface::class));
        self::assertSame($container->get(UnicodePasswordHasher::class), $container->get(PasswordHasherInterface::class));
    }

    #[Test]
    public function theHasherOfTheApplicationIsTheOnlyOne(): void
    {
        $container = $this->container(static function (ContainerBuilder $container): void {
            $container->register(PasswordHasherInterface::class, PlaintextPasswordHasher::class);
        });

        self::assertInstanceOf(PlaintextPasswordHasher::class, $container->get(PasswordHasherInterface::class));
        self::assertFalse($container->has(UnicodePasswordHasher::class));
    }

    #[Test]
    public function anApplicationWrapsItsOwn(): void
    {
        $container = $this->container(static function (ContainerBuilder $container): void {
            $container->register(PlaintextPasswordHasher::class, PlaintextPasswordHasher::class);
            $container->register(UnicodePasswordHasher::class, UnicodePasswordHasher::class)->setArguments([new Reference(PlaintextPasswordHasher::class)]);
            $container->setAlias(PasswordHasherInterface::class, UnicodePasswordHasher::class);
        });
        $hasher = $container->get(UnicodePasswordHasher::class);

        self::assertInstanceOf(UnicodePasswordHasher::class, $hasher);
        self::assertSame($hasher, $container->get(PasswordHasherInterface::class));
        self::assertSame("p\u{E3}o", $hasher->hash("pa\u{303}o"));
        self::assertTrue($hasher->verify("p\u{E3}o", "pa\u{303}o"));
        self::assertSame("p\u{E3}o", $hasher->rehash("pa\u{303}o", "pa\u{303}o"));
    }

    #[Test]
    public function aHasherThatArrivesTooLateStopsTheCompilation(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('two password hashers');

        $this->container(static function (ContainerBuilder $container): void {
            $container->addCompilerPass(new class implements CompilerPassInterface {
                public function process(ContainerBuilder $container): void
                {
                    $container->removeAlias(PasswordHasherInterface::class);
                    $container->register(PasswordHasherInterface::class, PlaintextPasswordHasher::class);
                }
            });
        });
    }

    /**
     * @param null|Closure(ContainerBuilder): void $application what the application binds before the defaults
     */
    private function container(?Closure $application = null): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);

        if ($application instanceof Closure) {
            $application($container);
        }

        FrameworkDefaults::register($container);

        foreach ($container->getDefinitions() as $id => $definition) {
            if (!in_array($id, ['service_container', PasswordHasherInterface::class, UnicodePasswordHasher::class, PlaintextPasswordHasher::class], true)) {
                $container->removeDefinition($id);
            }
        }

        foreach (array_keys($container->getAliases()) as $alias) {
            if ($alias !== PasswordHasherInterface::class) {
                $container->removeAlias($alias);
            }
        }

        // As a service that somebody uses: an unused one leaves the container.
        foreach ([PasswordHasherInterface::class, UnicodePasswordHasher::class] as $id) {
            if ($container->hasAlias($id)) {
                $container->getAlias($id)->setPublic(true);
            } elseif ($container->hasDefinition($id)) {
                $container->getDefinition($id)->setPublic(true);
            }
        }

        $container->addCompilerPass(new OnePasswordHasherPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->compile();

        return $container;
    }
}
