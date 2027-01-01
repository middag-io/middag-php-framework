<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver;

use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\OptionalFieldsDto;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\ProbeController;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * What `''` becomes in a mapped DTO (FW-019 "Empty strings"). There is no
 * denormalizer that turns `''` into `null`: Symfony's own treatment applies and
 * is documented. From a form (csv type conversion) a `?string` stays `''`, and
 * `?int`, `?float` and `?DateTimeImmutable` become `null`. A JSON `''` is not
 * converted. A DTO that wants to accept `''` says so with
 * `AtLeastOneOf([Blank, Length])`.
 *
 * @internal
 */
final class EmptyStringMappingTest extends TestCase
{
    #[Test]
    public function aNullableStringFromAFormIsTheEmptyString(): void
    {
        $dto = $this->map(Request::create('/', 'POST', ['nickname' => '']));

        self::assertSame('', $dto->nickname);
    }

    #[Test]
    public function aNullableIntFloatAndDateFromAFormAreNull(): void
    {
        $dto = $this->map(Request::create('/', 'POST', ['nickname' => 'x', 'age' => '', 'score' => '', 'starts_on' => '']));

        self::assertNull($dto->age);
        self::assertNull($dto->score);
        self::assertNull($dto->startsOn);
    }

    #[Test]
    public function aFilledFormFieldKeepsItsTypeConversion(): void
    {
        $dto = $this->map(Request::create('/', 'POST', ['age' => '41', 'score' => '1.5', 'starts_on' => '2026-12-24']));

        self::assertSame(41, $dto->age);
        self::assertSame(1.5, $dto->score);
        self::assertSame('2026-12-24', $dto->startsOn?->format('Y-m-d'));
    }

    #[Test]
    public function aFractionForAnIntegerIsRefusedAndNeverCut(): void
    {
        $requests = [
            Request::create('/', 'POST', ['age' => '1.9']),
            Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"age":1.9}'),
        ];

        // Symfony collects the error and still calls the constructor with the raw
        // value, so PHP tells of the cut. The object never reaches the action.
        set_error_handler(static fn (): bool => true, E_DEPRECATED);

        try {
            foreach ($requests as $request) {
                try {
                    $this->map($request);
                    self::fail('1.9 is not an integer.');
                } catch (HttpException $exception) {
                    self::assertSame(422, $exception->getStatusCode());
                }
            }
        } finally {
            restore_error_handler();
        }
    }

    #[Test]
    public function anEmptyStringInJsonStaysAnEmptyString(): void
    {
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"nickname":"","handle":""}');

        $dto = $this->map($request);

        self::assertSame('', $dto->nickname);
        self::assertSame('', $dto->handle);
    }

    #[Test]
    public function aJsonNullOrAnOmittedKeyIsNull(): void
    {
        $withNull = $this->map(Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"nickname":null,"age":null}'));
        $omitted = $this->map(Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}'));

        self::assertNull($withNull->nickname);
        self::assertNull($withNull->age);
        self::assertNull($omitted->nickname);
    }

    #[Test]
    public function atLeastOneOfBlankOrLengthAcceptsTheEmptyStringAndNull(): void
    {
        self::assertSame('', $this->map(Request::create('/', 'POST', ['handle' => '']))->handle);
        self::assertNull($this->map(Request::create('/', 'POST', ['nickname' => 'x']))->handle);
        self::assertSame('abc', $this->map(Request::create('/', 'POST', ['handle' => 'abc']))->handle);
    }

    #[Test]
    public function atLeastOneOfBlankOrLengthRefusesAShortValue(): void
    {
        try {
            $this->map(Request::create('/', 'POST', ['handle' => 'ab']));
            self::fail('"ab" is neither blank nor 3 characters long.');
        } catch (HttpException $httpException) {
            self::assertSame(422, $httpException->getStatusCode());

            $failed = $httpException->getPrevious();
            self::assertInstanceOf(ValidationFailedException::class, $failed);
            self::assertSame('handle', $failed->getViolations()[0]?->getPropertyPath());
        }
    }

    private function map(Request $request): OptionalFieldsDto
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(ProbeController::class, ProbeController::class)->addTag('controller.service_arguments');
        });

        $harness->handle($request, ProbeController::class . '::optionalFields');

        $probe = $harness->container->get(ProbeController::class);
        self::assertInstanceOf(ProbeController::class, $probe);
        self::assertInstanceOf(OptionalFieldsDto::class, $probe->received[0]);

        return $probe->received[0];
    }
}
