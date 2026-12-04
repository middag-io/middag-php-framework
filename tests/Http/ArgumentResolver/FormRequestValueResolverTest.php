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

use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\ArgumentResolver\FormRequestValueResolver;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\Greeter;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\RecordingFormRequest;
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
#[CoversClass(FormRequestValueResolver::class)]
final class FormRequestValueResolverTest extends TestCase
{
    #[Test]
    public function initializesWithTheRequestThenValidates(): void
    {
        $request = new Request();
        [$formRequest] = $this->resolver()->resolve($request, $this->argument());

        self::assertInstanceOf(RecordingFormRequest::class, $formRequest);
        self::assertSame($request, $formRequest->request);
        self::assertTrue($formRequest->validated);
    }

    #[Test]
    public function aFailedValidationIsTheValidationExceptionAndTheActionNeverSeesTheObject(): void
    {
        $this->expectException(MiddagValidationException::class);

        $this->resolver()->resolve(new Request(['invalid' => '1']), $this->argument());
    }

    #[Test]
    public function aNonFormRequestTypeIsLeftToTheNextResolver(): void
    {
        self::assertSame([], $this->resolver()->resolve(new Request(), new ArgumentMetadata('g', Greeter::class, false, false, null)));
    }

    #[Test]
    public function aFormRequestMissingFromTheLocatorIsANearMissNamingTheClassAndTheTag(): void
    {
        $this->expectException(NearMissValueResolverException::class);
        $this->expectExceptionMessage(RecordingFormRequest::class);
        $this->expectExceptionMessage('middag.form_request');

        (new FormRequestValueResolver(new ServiceLocator([])))->resolve(new Request(), $this->argument());
    }

    #[Test]
    public function aFormRequestIsAServiceWithConstructorDependenciesAndANewInstanceEachTime(): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(Greeter::class, Greeter::class);
            $container->register(RecordingFormRequest::class, RecordingFormRequest::class)
                ->setAutowired(true)
                ->setAutoconfigured(true);
            $container->getDefinition('argument_resolver.form_request')->setPublic(true);
        });

        $resolver = $harness->container->get('argument_resolver.form_request');
        self::assertInstanceOf(FormRequestValueResolver::class, $resolver);

        [$first] = $resolver->resolve(new Request(), $this->argument());
        [$second] = $resolver->resolve(new Request(), $this->argument());

        self::assertInstanceOf(RecordingFormRequest::class, $first);
        self::assertInstanceOf(Greeter::class, $first->greeter);
        self::assertNotSame($first, $second);
    }

    private function resolver(): FormRequestValueResolver
    {
        return new FormRequestValueResolver(new ServiceLocator([
            RecordingFormRequest::class => static fn (): RecordingFormRequest => new RecordingFormRequest(new Greeter()),
        ]));
    }

    private function argument(): ArgumentMetadata
    {
        return new ArgumentMetadata('request', RecordingFormRequest::class, false, false, null);
    }
}
