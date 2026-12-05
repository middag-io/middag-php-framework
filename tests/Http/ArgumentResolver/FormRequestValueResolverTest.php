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
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\PrivateMessageFormRequest;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\RecordingFormRequest;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use Middag\Framework\Translation\MessageWithDefault;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\NearMissValueResolverException;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;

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

        (new FormRequestValueResolver(new ServiceLocator([]), new ViolationKeyMap()))->resolve(new Request(), $this->argument());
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

    #[Test]
    public function aFormRequestFailureIsTranslatedByTheBoundTranslator(): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(TranslatorInterface::class, Translator::class)
                ->setFactory([PrivateMessageFormRequest::class, 'translator']);
            $container->register(PrivateMessageFormRequest::class, PrivateMessageFormRequest::class)
                ->setAutoconfigured(true);
            $container->getDefinition('argument_resolver.form_request')->setPublic(true);
        });
        $resolver = $harness->container->get('argument_resolver.form_request');
        self::assertInstanceOf(FormRequestValueResolver::class, $resolver);

        try {
            $resolver->resolve(Request::create('/x', 'POST', ['pin' => '123']), new ArgumentMetadata('request', PrivateMessageFormRequest::class, false, false, null));
            self::fail('The form request should not validate.');
        } catch (MiddagValidationException $middagValidationException) {
            $error = $middagValidationException->errors()['pin'];
            self::assertInstanceOf(MessageWithDefault::class, $error);
            self::assertSame('Curto demais: ….', $error->defaultMessage);
            self::assertStringNotContainsString('123', (string) json_encode($error));
        }
    }

    private function resolver(): FormRequestValueResolver
    {
        return new FormRequestValueResolver(new ServiceLocator([
            RecordingFormRequest::class => static fn (): RecordingFormRequest => new RecordingFormRequest(new Greeter()),
        ]), new ViolationKeyMap());
    }

    private function argument(): ArgumentMetadata
    {
        return new ArgumentMetadata('request', RecordingFormRequest::class, false, false, null);
    }
}
