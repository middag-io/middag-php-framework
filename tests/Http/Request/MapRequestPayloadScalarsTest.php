<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Request;

use Closure;
use DateTimeImmutable;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Tests\Http\Fixture\MappedTicketDto;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Middag\Framework\Translation\MessageWithDefault;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Throwable;

/**
 * What the request payload mapping does with a DTO, through `#[MapRequestPayload]`
 * on a form body: field names, types, constraint errors as translatable
 * messages. A failure reaches the client as a {@see MiddagValidationException}.
 *
 * @internal
 */
#[CoversNothing]
final class MapRequestPayloadScalarsTest extends TestCase
{
    #[Test]
    public function hydratesAndCoercesScalarTypes(): void
    {
        [$dto] = $this->submit('ticket', [
            'subject' => 'Printer down',
            'priority' => 'high',
            'customer_id' => '42', // a numeric string coerces into the int property
        ]);

        self::assertInstanceOf(MappedTicketDto::class, $dto);
        self::assertSame('Printer down', $dto->subject);
        self::assertSame('high', $dto->priority);
        self::assertSame(42, $dto->customerId);
        self::assertNull($dto->agentId);
    }

    #[Test]
    public function mapsSnakeCaseInputToCamelCaseProperties(): void
    {
        [$dto] = $this->submit('ticket', [
            'subject' => 'Slow VPN',
            'priority' => 'low',
            'customer_id' => 7,
            'agent_id' => 9,
        ]);

        self::assertInstanceOf(MappedTicketDto::class, $dto);
        self::assertSame(9, $dto->agentId);
    }

    #[Test]
    public function throwsWithFieldErrorsOnMissingRequiredAndBadChoice(): void
    {
        $failure = $this->failure('ticket', [
            'priority' => 'bogus',
            'customer_id' => 5,
        ]);

        $errors = $failure->errors();

        self::assertArrayHasKey('subject', $errors);  // NotBlank on the absent required field
        self::assertArrayHasKey('priority', $errors); // outside the allowed choices
        self::assertArrayNotHasKey('customer_id', $errors);
    }

    #[Test]
    public function reportsTypeMismatchAsFieldError(): void
    {
        $failure = $this->failure('ticket', [
            'subject' => 'Disk full',
            'priority' => 'normal',
            'customer_id' => 'not-a-number', // cannot coerce into int
        ]);

        self::assertArrayHasKey('customer_id', $failure->errors());
    }

    #[Test]
    public function constraintErrorsAreTranslatableMessages(): void
    {
        $priority = $this->failure('ticket', [
            'priority' => 'bogus',
            'customer_id' => 5,
        ])->errors()['priority'];

        self::assertInstanceOf(MessageWithDefault::class, $priority);
        self::assertSame('validators', $priority->domain);
        self::assertStringStartsWith('validation.', $priority->key);
    }

    #[Test]
    public function denormalizationErrorRoutesThroughTheTranslatorNotAHardcodedString(): void
    {
        $raw = $this->failure('ticket', [
            'subject' => 'Disk full',
            'priority' => 'normal',
            'customer_id' => 'not-a-number',
        ])->errors()['customer_id'];

        // The field may carry a single MessageWithDefault or a list when additional
        // constraint violations fire on the same field (e.g. NotNull after type error).
        $first = is_array($raw) ? $raw[0] : $raw;
        self::assertInstanceOf(MessageWithDefault::class, $first);
        self::assertSame('validation.invalid_type', $first->key);  // was hardcoded 'This value is not valid.'

        // The expected type travels with the error, so the client can say
        // which type it was, as Symfony's own message does.
        self::assertSame('int', $first->params['{{ type }}'] ?? null);
        self::assertSame('This value should be of type int.', $first->defaultMessage);
    }

    #[Test]
    public function theTypeErrorNamesTheTypeAndNotTheValueTheClientSent(): void
    {
        $raw = $this->failure('ticket', [
            'subject' => 'Disk full',
            'priority' => 'normal',
            'customer_id' => 'swordfish',
        ])->errors()['customer_id'];

        $first = is_array($raw) ? $raw[0] : $raw;
        self::assertInstanceOf(MessageWithDefault::class, $first);

        self::assertSame(['{{ type }}' => 'int'], $first->params);
        self::assertStringNotContainsString('swordfish', (string) $first->defaultMessage, 'the posted value stays out of the message');
        self::assertStringNotContainsString('swordfish', implode('|', array_map(strval(...), $first->params)));
    }

    #[Test]
    public function coercesFloatAndBoolAndSkipsUntypedAndNonBuiltinProperties(): void
    {
        [$dto] = $this->submit('scalars', [
            'ratio' => '3.5',      // numeric string → float
            'enabled' => 'true',   // truthy string → bool
        ]);

        self::assertInstanceOf(PayloadScalarsScalars::class, $dto);
        self::assertSame(3.5, $dto->ratio);
        self::assertTrue($dto->enabled);
        self::assertNull($dto->at);
    }

    #[Test]
    public function leavesUncoercibleFloatAndBoolStringsForTheDenormalizer(): void
    {
        // Neither string is coercible, so both surface as denormalization field errors.
        $failure = $this->failure('scalars', [
            'ratio' => 'not-a-number',
            'enabled' => 'maybe',
        ]);

        self::assertNotSame([], $failure->errors());
    }

    #[Test]
    public function reportsConstructorArgumentTypeErrorAsFieldError(): void
    {
        // A promoted, required int constructor arg fed a non-numeric string is
        // collected as a denormalization field error rather than a fatal TypeError.
        $failure = $this->failure('quantity', ['quantity' => 'not-an-int']);

        self::assertNotSame([], $failure->errors());
    }

    /**
     * @param array<string, mixed> $input
     */
    private function failure(string $action, array $input): MiddagValidationException
    {
        [, $thrown, $response] = $this->submit($action, $input);

        self::assertSame(422, $response->getStatusCode());
        self::assertInstanceOf(MiddagValidationException::class, $thrown);

        return $thrown;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{0: null|object, 1: null|Throwable, 2: Response} the mapped DTO, the throwable of `kernel.exception`, the response
     */
    private function submit(string $action, array $input): array
    {
        $controller = new PayloadScalarsController();
        $thrown = null;

        $response = KernelHarness::create()
            ->controller(PayloadScalarsController::class, $controller)
            ->route($action, '/dto', [PayloadScalarsController::class, $action], ['POST'])
            ->build(static function (ContainerBuilder $container) use (&$thrown): void {
                $container->register('test.capture', PayloadScalarsCapture::class)
                    ->setArguments([static function (Throwable $throwable) use (&$thrown): void {
                        $thrown = $throwable;
                    }])
                    ->addTag('kernel.event_listener', ['event' => 'kernel.exception', 'method' => 'capture', 'priority' => 0]);
            })
            ->handleRequest(Request::create('/dto', 'POST', $input));

        return [$controller->received, $thrown, $response];
    }
}

/**
 * @internal
 */
final readonly class PayloadScalarsCapture
{
    /**
     * @param Closure(Throwable): void $sink
     */
    public function __construct(private Closure $sink) {}

    public function capture(ExceptionEvent $event): void
    {
        ($this->sink)($event->getThrowable());
    }
}

/**
 * @internal
 */
final class PayloadScalarsScalars
{
    public float $ratio = 0.0;

    public bool $enabled = false;

    public int|string $unionTyped = 0;     // a union type is not mapped from a scalar

    public ?DateTimeImmutable $at = null;  // a non-builtin type is left alone
}

/**
 * @internal
 */
final class PayloadScalarsQuantity
{
    public function __construct(public int $quantity) {}
}

/**
 * @internal
 */
final class PayloadScalarsController
{
    public ?object $received = null;

    public function ticket(#[MapRequestPayload] MappedTicketDto $dto): Response
    {
        $this->received = $dto;

        return new Response('ok');
    }

    public function scalars(#[MapRequestPayload] PayloadScalarsScalars $dto): Response
    {
        $this->received = $dto;

        return new Response('ok');
    }

    public function quantity(#[MapRequestPayload] PayloadScalarsQuantity $dto): Response
    {
        $this->received = $dto;

        return new Response('ok');
    }
}
