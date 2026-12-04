<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Container;

use Middag\Framework\Http\ArgumentResolver\ArgumentResolverDefinitions;
use Middag\Framework\Http\ArgumentResolver\FormRequestValueResolver;
use Middag\Framework\Http\ArgumentResolver\FormValueResolver;
use Middag\Framework\Http\ArgumentResolver\InertiaValueResolver;
use Middag\Framework\Kernel\Container\ControllerLocatorPass;
use Middag\Framework\Kernel\Container\TaggedLocatorPass;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\Greeter;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\ProbeController;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\RecordingForm;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\UntaggedController;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\PublicIdsPass;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * @internal
 */
#[CoversClass(ControllerLocatorPass::class)]
#[CoversClass(TaggedLocatorPass::class)]
final class ControllerLocatorPassTest extends TestCase
{
    #[Test]
    public function theLocatorHoldsEveryTaggedControllerAndNothingElse(): void
    {
        $container = new ContainerBuilder();
        $container->register(ProbeController::class, ProbeController::class)->addTag('controller.service_arguments');
        $container->register(UntaggedController::class, UntaggedController::class);
        $container->register(Greeter::class, Greeter::class);
        $container->addCompilerPass(new ControllerLocatorPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $container->addCompilerPass(new PublicIdsPass([ControllerLocatorPass::LOCATOR_ID]), PassConfig::TYPE_BEFORE_REMOVING);
        $container->compile();

        $locator = $container->get(ControllerLocatorPass::LOCATOR_ID);

        self::assertInstanceOf(ServiceLocator::class, $locator);
        self::assertTrue($locator->has(ProbeController::class));
        self::assertFalse($locator->has(UntaggedController::class));
        self::assertFalse($locator->has(Greeter::class));
        self::assertInstanceOf(ProbeController::class, $locator->get(ProbeController::class));
    }

    #[Test]
    public function anAbstractDefinitionIsSkipped(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('abstract.controller', (new Definition(ProbeController::class))->setAbstract(true)->addTag('controller.service_arguments'));
        $container->addCompilerPass(new ControllerLocatorPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $container->addCompilerPass(new PublicIdsPass([ControllerLocatorPass::LOCATOR_ID]), PassConfig::TYPE_BEFORE_REMOVING);
        $container->compile();

        $locator = $container->get(ControllerLocatorPass::LOCATOR_ID);
        self::assertInstanceOf(ServiceLocator::class, $locator);
        self::assertFalse($locator->has('abstract.controller'));
    }

    #[Test]
    public function aTaggedLocatorHoldsOnlyItsOwnTag(): void
    {
        $container = new ContainerBuilder();
        $container->register(RecordingForm::class, RecordingForm::class)->addTag('middag.form');
        $container->register(Greeter::class, Greeter::class)->addTag('middag.inertia_entry');
        $container->addCompilerPass(new TaggedLocatorPass('middag.form', 'test.form_locator'), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $container->addCompilerPass(new TaggedLocatorPass('middag.inertia_entry', 'test.inertia_locator'), PassConfig::TYPE_BEFORE_OPTIMIZATION);
        $container->addCompilerPass(new PublicIdsPass(['test.form_locator', 'test.inertia_locator']), PassConfig::TYPE_BEFORE_REMOVING);
        $container->compile();

        $forms = $container->get('test.form_locator');
        $entries = $container->get('test.inertia_locator');

        self::assertInstanceOf(ServiceLocator::class, $forms);
        self::assertInstanceOf(ServiceLocator::class, $entries);
        self::assertTrue($forms->has(RecordingForm::class));
        self::assertFalse($forms->has(Greeter::class));
        self::assertTrue($entries->has(Greeter::class));
        self::assertFalse($entries->has(RecordingForm::class));
    }

    #[Test]
    public function autoconfigurationTagsFormsNonSharedAndTheLocatorHandsOutNewInstances(): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(RecordingForm::class, RecordingForm::class)->setAutoconfigured(true);
            $container->addCompilerPass(new PublicIdsPass([ArgumentResolverDefinitions::FORM_LOCATOR]), PassConfig::TYPE_BEFORE_REMOVING);
        });

        $locator = $harness->container->get(ArgumentResolverDefinitions::FORM_LOCATOR);

        self::assertInstanceOf(ServiceLocator::class, $locator);
        self::assertNotSame($locator->get(RecordingForm::class), $locator->get(RecordingForm::class));
    }

    #[Test]
    public function theOwnResolversTakeTheirTagConstants(): void
    {
        self::assertSame('middag.form', FormValueResolver::TAG);
        self::assertSame('middag.form_request', FormRequestValueResolver::TAG);
        self::assertSame('middag.inertia_entry', InertiaValueResolver::TAG);
    }
}
