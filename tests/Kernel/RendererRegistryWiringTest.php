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

use Middag\Framework\Form\Renderer\InertiaFieldMapper;
use Middag\Framework\Form\Renderer\InertiaRenderer;
use Middag\Framework\Form\Renderer\RendererRegistry;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Tests\Form\Renderer\Fixture\HtmlFormRenderer;
use Middag\Framework\Tests\Form\Renderer\Fixture\PropsFormRenderer;
use Middag\Framework\Translation\MissingTexts;
use Middag\Framework\Translation\ScreenText;
use Middag\Ui\Shared\Enum\RenderTarget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * The default renderer registry is fed by the `middag.form_renderer` tag.
 *
 * @internal
 */
#[CoversClass(FrameworkDefaults::class)]
#[CoversClass(RendererRegistry::class)]
final class RendererRegistryWiringTest extends TestCase
{
    #[Test]
    public function theDefaultRegistryHoldsTheInertiaRenderer(): void
    {
        $registry = $this->registry(new ContainerBuilder());

        self::assertInstanceOf(InertiaRenderer::class, $registry->get(RenderTarget::Props));
    }

    #[Test]
    public function anExistingRegistryDefinitionIsNotReplaced(): void
    {
        $container = new ContainerBuilder();
        $container->register(RendererRegistry::class, RendererRegistry::class)
            ->setArguments([[new HtmlFormRenderer()]]);

        $registry = $this->registry($container);

        self::assertInstanceOf(HtmlFormRenderer::class, $registry->get(RenderTarget::Html));
        $this->expectException(RuntimeException::class);
        $registry->get(RenderTarget::Props);
    }

    #[Test]
    public function aTaggedRendererJoinsTheRegistryWithoutRedeclaringIt(): void
    {
        $container = new ContainerBuilder();
        $container->register(HtmlFormRenderer::class, HtmlFormRenderer::class)->addTag(RendererRegistry::TAG);
        $container->register(PropsFormRenderer::class, PropsFormRenderer::class)->addTag(RendererRegistry::TAG);

        $registry = $this->registry($container);

        self::assertInstanceOf(HtmlFormRenderer::class, $registry->get(RenderTarget::Html));
        self::assertInstanceOf(PropsFormRenderer::class, $registry->get(RenderTarget::Props), 'A renderer tagged without a priority replaces the default of its target.');
    }

    private function registry(ContainerBuilder $container): RendererRegistry
    {
        FrameworkDefaults::register($container);

        $slim = new ContainerBuilder(new ParameterBag($container->getParameterBag()->all()));
        foreach ([RendererRegistry::class, InertiaRenderer::class, InertiaFieldMapper::class, ScreenText::class, MissingTexts::class, HtmlFormRenderer::class, PropsFormRenderer::class] as $id) {
            if ($container->hasDefinition($id)) {
                $slim->setDefinition($id, $container->getDefinition($id));
            }
        }
        $slim->getDefinition(RendererRegistry::class)->setPublic(true);
        $slim->compile();

        $registry = $slim->get(RendererRegistry::class);
        self::assertInstanceOf(RendererRegistry::class, $registry);

        return $registry;
    }
}
