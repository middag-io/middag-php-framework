<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver;

use Middag\Framework\Http\ArgumentResolver\FormValueResolver;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\Greeter;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\PayloadDto;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\ProbeController;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\RecordingForm;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\NearMissValueResolverException;

/**
 * @internal
 */
#[CoversClass(FormValueResolver::class)]
final class FormValueResolverTest extends TestCase
{
    #[Test]
    public function hydratesAndValidatesOnAnUnsafeMethod(): void
    {
        $resolver = $this->resolver();

        $request = Request::create('/x', 'POST', ['title' => 'A']);
        [$form] = $resolver->resolve($request, $this->argument());

        self::assertInstanceOf(RecordingForm::class, $form);
        self::assertSame(['title' => 'A'], $form->hydrated);
        self::assertTrue($form->validated);
    }

    #[Test]
    public function readsAJsonPayloadOnAnUnsafeMethod(): void
    {
        $request = Request::create('/x', 'PATCH', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"title":"J"}');
        [$form] = $this->resolver()->resolve($request, $this->argument());

        self::assertInstanceOf(RecordingForm::class, $form);
        self::assertSame(['title' => 'J'], $form->hydrated);
    }

    #[Test]
    public function returnsTheEmptyFormOnASafeMethod(): void
    {
        [$form] = $this->resolver()->resolve(Request::create('/x', 'GET', ['title' => 'A']), $this->argument());

        self::assertInstanceOf(RecordingForm::class, $form);
        self::assertNull($form->hydrated);
        self::assertFalse($form->validated);
    }

    #[Test]
    public function aNonFormTypeIsLeftToTheNextResolver(): void
    {
        self::assertSame([], $this->resolver()->resolve(new Request(), new ArgumentMetadata('g', Greeter::class, false, false, null)));
        self::assertSame([], $this->resolver()->resolve(new Request(), new ArgumentMetadata('g', 'int', false, false, null)));
        self::assertSame([], $this->resolver()->resolve(new Request(), new ArgumentMetadata('g', null, false, false, null)));
    }

    #[Test]
    public function aFormMissingFromTheLocatorIsANearMissNamingTheClassAndTheTag(): void
    {
        $resolver = new FormValueResolver(new ServiceLocator([]));

        $this->expectException(NearMissValueResolverException::class);
        $this->expectExceptionMessage(RecordingForm::class);
        $this->expectExceptionMessage('middag.form');

        $resolver->resolve(new Request(), $this->argument());
    }

    #[Test]
    public function everyResolutionThroughTheTaggedLocatorIsANewInstance(): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(RecordingForm::class, RecordingForm::class)->setAutoconfigured(true);
            $container->getDefinition('argument_resolver.form')->setPublic(true);
        });

        $resolver = $harness->container->get('argument_resolver.form');
        self::assertInstanceOf(FormValueResolver::class, $resolver);

        [$first] = $resolver->resolve(new Request(), $this->argument());
        [$second] = $resolver->resolve(new Request(), $this->argument());

        self::assertInstanceOf(RecordingForm::class, $first);
        self::assertNotSame($first, $second, 'a form is a non-shared service');
    }

    /**
     * FW-003: a form request is never required for a form or for a mapped DTO.
     * Nothing tagged `middag.form_request` is registered here, and both still
     * resolve.
     */
    #[Test]
    public function aFormAndAMappedDtoNeedNoFormRequestService(): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(RecordingForm::class, RecordingForm::class)->setAutoconfigured(true)->setShared(false);
            $container->register(ProbeController::class, ProbeController::class)->addTag('controller.service_arguments');
            $container->getDefinition('argument_resolver.form')->setPublic(true);
        });

        self::assertSame([], $harness->container->findTaggedServiceIds('middag.form_request'));

        $resolver = $harness->container->get('argument_resolver.form');
        self::assertInstanceOf(FormValueResolver::class, $resolver);
        [$form] = $resolver->resolve(Request::create('/x', 'POST', ['title' => 'A']), $this->argument());
        self::assertInstanceOf(RecordingForm::class, $form);
        self::assertTrue($form->validated);

        $harness->handle(Request::create('/', 'POST', ['price' => '5', 'full_name' => 'Ada']), ProbeController::class . '::payload');

        $probe = $harness->container->get(ProbeController::class);
        self::assertInstanceOf(ProbeController::class, $probe);
        self::assertInstanceOf(PayloadDto::class, $probe->received[0]);
    }

    private function resolver(): FormValueResolver
    {
        return new FormValueResolver(new ServiceLocator([RecordingForm::class => static fn (): RecordingForm => new RecordingForm()]));
    }

    private function argument(): ArgumentMetadata
    {
        return new ArgumentMetadata('form', RecordingForm::class, false, false, null);
    }
}
