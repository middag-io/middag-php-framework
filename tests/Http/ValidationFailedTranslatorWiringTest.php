<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http;

use Middag\Framework\Http\EventListener\ValidationFailedListener;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Validation\ValidationErrorBag;
use Middag\Framework\Kernel\Container\KernelPasses;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The container's translator reaches the validation failure listener, through
 * the error bag it holds, as a reference to the bound service and never as a
 * definition of its own.
 *
 * @internal
 */
#[CoversClass(HttpKernelFactory::class)]
final class ValidationFailedTranslatorWiringTest extends TestCase
{
    #[Test]
    public function theBagTakesTheBoundTranslatorByReference(): void
    {
        $container = $this->container();
        $argument = $container->getDefinition(ValidationErrorBag::class)->getArgument('$translator');

        self::assertInstanceOf(Reference::class, $argument);
        self::assertSame(TranslatorInterface::class, (string) $argument);
    }

    #[Test]
    public function theListenerTakesTheBagByReference(): void
    {
        $argument = $this->container()->getDefinition('middag.listener.validation_failed')->getArgument(0);

        self::assertInstanceOf(Reference::class, $argument);
        self::assertSame(ValidationErrorBag::class, (string) $argument);
    }

    #[Test]
    public function theListenerEndsUpWithTheContainersTranslatorInstance(): void
    {
        $container = $this->container();
        $container->register(TranslatorInterface::class, Translator::class)->setArguments(['en'])->setPublic(true);
        $container->getDefinition('middag.listener.validation_failed')->setPublic(true);
        $container->compile();

        $listener = $container->get('middag.listener.validation_failed');
        self::assertInstanceOf(ValidationFailedListener::class, $listener);

        $bag = (new ReflectionProperty(ValidationFailedListener::class, 'errorBag'))->getValue($listener);
        self::assertInstanceOf(ValidationErrorBag::class, $bag);
        self::assertSame($container->get(TranslatorInterface::class), (new ReflectionProperty(ValidationErrorBag::class, 'translator'))->getValue($bag));
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(RouteCollection::class, RouteCollection::class);
        KernelPasses::register($container);

        return $container;
    }
}
