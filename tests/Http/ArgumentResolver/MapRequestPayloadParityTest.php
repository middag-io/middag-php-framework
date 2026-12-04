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

use DateTimeImmutable;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\DateDto;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\PayloadDto;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\ProbeController;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\SerializedNameDto;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * `#[MapRequestPayload]` on the framework's request serializer gives the same
 * results as on Symfony's own wiring, on 7.4 and on 8.1.
 *
 * The case table follows `RequestPayloadValueResolverTest` of
 * `symfony/http-kernel` 7.4 and 8.1 (the `testRequestInput*`,
 * `testRequestContent*`, `testValidationNotPassed`, `testUnsupportedMedia`,
 * `testRequestPayloadValidationErrorCustomStatusCode` and
 * `testRequestArray` groups), restricted to behaviour that is the same on both
 * lines. The differences the framework accepts (listener priority, files in a
 * form payload, `mapWhenEmpty`, variadics) are not asserted here. The cases that
 * only exist for the framework are the snake_case wire names, the
 * `#[SerializedName]` precedence and the 415 for XML.
 *
 * @internal
 */
#[CoversNothing]
final class MapRequestPayloadParityTest extends TestCase
{
    #[Test]
    #[DataProvider('mapped')]
    public function mapsTheBody(Request $request, string $action, ?PayloadDto $expected): void
    {
        [, $probe] = $this->dispatch($request, $action);

        self::assertEquals([$expected], $probe->received);
    }

    /**
     * @return iterable<string, array{Request, string, null|PayloadDto}>
     */
    public static function mapped(): iterable
    {
        yield 'json body' => [self::json('{"price":50,"full_name":"Ada Lovelace"}'), 'payload', new PayloadDto(50, 'Ada Lovelace')];

        yield 'json suffix format' => [self::json('{"price":50,"full_name":"Ada"}', 'application/vnd.api+json'), 'payload', new PayloadDto(50, 'Ada')];

        yield 'form body converts the strings (csv type conversion)' => [Request::create('/', 'POST', ['price' => '50', 'full_name' => 'Ada']), 'payload', new PayloadDto(50, 'Ada')];

        yield 'extra keys are ignored' => [self::json('{"price":1,"full_name":"A","unknown":true}'), 'payload', new PayloadDto(1, 'A')];

        yield 'json accepted when acceptFormat is json' => [self::json('{"price":50,"full_name":"Ada"}'), 'payloadJsonOnly', new PayloadDto(50, 'Ada')];
    }

    #[Test]
    public function wireNamesAreSnakeCase(): void
    {
        [, $probe] = $this->dispatch(self::json('{"price":3,"full_name":"Snake"}'), 'payload');

        $dto = $probe->received[0];
        self::assertInstanceOf(PayloadDto::class, $dto);
        self::assertSame('Snake', $dto->fullName);
    }

    #[Test]
    #[IgnoreDeprecations] // Symfony 8.2 deprecates the PHP-name key, which is what this case sends
    public function aCamelCaseKeyIsNotTheWireName(): void
    {
        $this->assertFails(self::json('{"price":3,"fullName":"Camel"}'), 'payload', 422, static fn (ValidationFailedException $e) => self::assertNotEmpty($e->getViolations()));
    }

    #[Test]
    public function aSerializedNameWinsOverTheSnakeCaseConversion(): void
    {
        [, $probe] = $this->dispatch(self::json('{"legacy_title":"Old"}'), 'serializedName');

        self::assertEquals([new SerializedNameDto('Old')], $probe->received);
    }

    #[Test]
    public function aValidationFailureIs422WithTheValidationFailedExceptionAsPrevious(): void
    {
        $this->assertFails(self::json('{"price":-1,"full_name":"A"}'), 'payload', 422, static function (ValidationFailedException $e): void {
            self::assertSame('price', $e->getViolations()[0]->getPropertyPath());
        });
    }

    #[Test]
    public function aTypeMismatchIs422(): void
    {
        $this->assertFails(self::json('{"price":"abc","full_name":"A"}'), 'payload', 422, static function (ValidationFailedException $e): void {
            self::assertSame('price', $e->getViolations()[0]->getPropertyPath());
        });
    }

    #[Test]
    public function aFormTypeMismatchIs422(): void
    {
        $this->assertFails(Request::create('/', 'POST', ['price' => 'abc', 'full_name' => 'A']), 'payload', 422, static fn (ValidationFailedException $e) => self::assertNotEmpty($e->getViolations()));
    }

    #[Test]
    public function aMissingRequiredFieldIs422(): void
    {
        $this->assertFails(self::json('{"price":5}'), 'payload', 422, static fn (ValidationFailedException $e) => self::assertNotEmpty($e->getViolations()));
    }

    #[Test]
    public function theQueryStringIsNotReadByThePayloadAttribute(): void
    {
        $this->assertFails(Request::create('/?price=5&full_name=Ada', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}'), 'payload', 422, static fn (ValidationFailedException $e) => self::assertNotEmpty($e->getViolations()));
    }

    #[Test]
    public function aCustomValidationFailedStatusCodeIsUsed(): void
    {
        $this->assertFails(self::json('{"price":-1,"full_name":"A"}'), 'payloadStatus', 400, static fn (ValidationFailedException $e) => self::assertNotEmpty($e->getViolations()));
    }

    #[Test]
    public function malformedJsonIs400(): void
    {
        $this->expectException(BadRequestHttpException::class);

        $this->dispatch(self::json('{"price":'), 'payload');
    }

    #[Test]
    public function anUnsupportedContentTypeIs415(): void
    {
        $this->expectException(UnsupportedMediaTypeHttpException::class);

        $this->dispatch(Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'price=5'), 'payload');
    }

    #[Test]
    public function anXmlBodyIs415BecauseTheRequestSerializerHasNoXmlEncoder(): void
    {
        $this->expectException(UnsupportedMediaTypeHttpException::class);

        $this->dispatch(Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/xml'], '<r><price>5</price><full_name>A</full_name></r>'), 'payload');
    }

    #[Test]
    public function aFormBodyIs415WhenTheAttributeAcceptsJsonOnly(): void
    {
        $this->expectException(UnsupportedMediaTypeHttpException::class);

        $this->dispatch(Request::create('/', 'POST', ['price' => '5', 'full_name' => 'A']), 'payloadJsonOnly');
    }

    #[Test]
    public function aListOfDtosIsMappedWithTheTypeOption(): void
    {
        [, $probe] = $this->dispatch(self::json('[{"price":1,"full_name":"A"},{"price":2,"full_name":"B"}]'), 'payloadList');

        self::assertEquals([[new PayloadDto(1, 'A'), new PayloadDto(2, 'B')]], $probe->received);
    }

    #[Test]
    public function aFormDateWithTheContextFormatMapsWithoutADeprecation(): void
    {
        [, $probe] = $this->dispatch(Request::create('/', 'POST', ['due_on' => '2026-12-24']), 'date');

        $dto = $probe->received[0];
        self::assertInstanceOf(DateDto::class, $dto);
        self::assertEquals(new DateTimeImmutable('2026-12-24 00:00:00'), $dto->dueOn);
    }

    #[Test]
    public function aDateOutsideTheFormatIsAFieldError(): void
    {
        $this->assertFails(Request::create('/', 'POST', ['due_on' => '24/12/2026']), 'date', 422, static function (ValidationFailedException $e): void {
            self::assertSame('dueOn', $e->getViolations()[0]->getPropertyPath());
        });
    }

    /**
     * @param null|callable(ValidationFailedException): mixed $assert
     */
    private function assertFails(Request $request, string $action, int $status, ?callable $assert = null): void
    {
        try {
            $this->dispatch($request, $action);
        } catch (HttpException $httpException) {
            self::assertSame($status, $httpException->getStatusCode());
            $previous = $httpException->getPrevious();
            self::assertInstanceOf(ValidationFailedException::class, $previous);

            if ($assert !== null) {
                $assert($previous);
            }

            return;
        }

        self::fail('The mapping should have failed.');
    }

    /**
     * @return array{ResolverHarness, ProbeController}
     */
    private function dispatch(Request $request, string $action): array
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(ProbeController::class, ProbeController::class)->addTag('controller.service_arguments');
        });

        $harness->handle($request, ProbeController::class . '::' . $action);

        $probe = $harness->container->get(ProbeController::class);
        self::assertInstanceOf(ProbeController::class, $probe);

        return [$harness, $probe];
    }

    private static function json(string $body, string $contentType = 'application/json'): Request
    {
        return Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => $contentType], $body);
    }
}
