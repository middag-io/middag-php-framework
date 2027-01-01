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

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Form\ConditionEvaluator;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Schema\FieldSchemaReader;
use Middag\Framework\Form\Validation\ServerConstraints;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Http\ArgumentResolver\RouteDateValueResolver;
use Middag\Framework\Http\EventListener\ValidationFailedListener;
use Middag\Framework\Http\Serializer\FieldDateInputLoader;
use Middag\Framework\Http\Serializer\IsoDateTimeNormalizer;
use Middag\Framework\Http\Validation\ValidationErrorBag;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;
use Middag\Framework\Shared\Date\InputZoneClock;
use Middag\Framework\Shared\Date\IsoDateParser;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\FieldDateDto;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\InheritedFieldDateDto;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\IsoDateDto;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\ProbeController;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use Middag\Framework\Tests\Shared\Fixture\FixedInputTimeZone;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Shared\Enum\FieldType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Validator\Validation;

/**
 * The date input rule on a request DTO (machine to machine): a date property
 * with no declared format takes ISO 8601 only, a date-time must carry an
 * offset, and everything else is a 422 field error under the wire name. A
 * `#[Field]` date property is human input: a date-time without an offset is
 * read in the input time zone, as the form engine reads it. A
 * calendar date is 00:00 in the bound input time zone, which no part of the
 * request can change.
 *
 * @internal
 */
#[CoversClass(IsoDateTimeNormalizer::class)]
#[CoversClass(FieldDateInputLoader::class)]
#[CoversClass(InputZoneClock::class)]
#[CoversClass(RouteDateValueResolver::class)]
final class DateInputRuleTest extends TestCase
{
    #[Test]
    #[DataProvider('accepted')]
    public function anIsoValueMapsToItsInstant(string $value, string $utc): void
    {
        foreach ([$this->json($value), Request::create('/', 'POST', ['starts_at' => $value])] as $request) {
            self::assertSame($utc, $this->utc($this->mapped($request)->startsAt));
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function accepted(): iterable
    {
        yield 'offset' => ['2026-12-11T10:00-03:00', '2026-12-11T13:00:00Z'];

        yield 'Z' => ['2026-12-11T10:00Z', '2026-12-11T10:00:00Z'];

        yield 'seconds and fraction' => ['2026-12-11T10:00:30.250+00:00', '2026-12-11T10:00:30Z'];

        yield 'calendar date' => ['2026-12-11', '2026-12-11T00:00:00Z'];
    }

    #[Test]
    #[DataProvider('refused')]
    public function aRefusedValueIsA422FieldErrorUnderTheWireName(mixed $value): void
    {
        $errors = $this->fieldErrors($this->json($value));

        self::assertSame(['starts_at'], array_keys($errors));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function refused(): iterable
    {
        yield 'no offset' => ['2026-12-11T10:00'];

        yield 'no offset, seconds' => ['2026-12-11T10:00:00'];

        yield 'relative text' => ['next monday'];

        yield 'tomorrow' => ['tomorrow'];

        yield 'relative offset' => ['+1 day'];

        yield 'slash' => ['11/12/2026'];

        yield 'two-digit year' => ['26-12-11'];

        yield 'impossible date' => ['2026-02-30'];

        yield 'impossible time' => ['2026-12-11T25:00Z'];

        yield 'number' => [1765447200];

        yield 'numeric string' => ['1765447200'];
    }

    #[Test]
    public function aFormPostToADtoFollowsTheMachineRuleToo(): void
    {
        self::assertSame(['starts_at'], array_keys($this->fieldErrors(Request::create('/', 'POST', ['starts_at' => '2026-12-11T10:00']))));
        self::assertSame(['starts_at'], array_keys($this->fieldErrors(Request::create('/', 'POST', ['starts_at' => 'next monday']))));
    }

    #[Test]
    public function aQueryDtoFollowsTheRule(): void
    {
        $dto = $this->mapped(Request::create('/', 'GET', ['starts_at' => '2026-12-11T10:00-03:00']), 'isoDateQuery');
        self::assertSame('2026-12-11T13:00:00Z', $this->utc($dto->startsAt));

        self::assertSame(['starts_at'], array_keys($this->fieldErrors(Request::create('/', 'GET', ['starts_at' => '11/12/2026']), 'isoDateQuery')));
    }

    #[Test]
    public function aCalendarDateIsMidnightInTheBoundInputTimeZone(): void
    {
        $dto = $this->mapped($this->json('2026-12-11'), 'isoDate', 'America/Sao_Paulo');

        self::assertSame('2026-12-11T03:00:00Z', $this->utc($dto->startsAt));
    }

    #[Test]
    public function theClientCannotChooseTheTimeZoneThroughTheRequest(): void
    {
        $request = Request::create(
            '/?timezone=Asia/Tokyo&tz=Asia/Tokyo',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_TIME_ZONE' => 'Asia/Tokyo', 'HTTP_X_TIMEZONE' => 'Asia/Tokyo'],
            (string) json_encode(['starts_at' => '2026-12-11', 'timezone' => 'Asia/Tokyo', 'datetime_timezone' => 'Asia/Tokyo']),
        );

        self::assertSame('2026-12-11T00:00:00Z', $this->utc($this->mapped($request)->startsAt));

        // Nor can it make a date-time without an offset acceptable.
        $request = Request::create('/?timezone=UTC', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TIMEZONE' => 'UTC'], (string) json_encode(['starts_at' => '2026-12-11T10:00', 'timezone' => 'UTC']));
        self::assertSame(['starts_at'], array_keys($this->fieldErrors($request)));
    }

    #[Test]
    public function theFormAndTheDtoGiveTheSameInstantForTheSameInputWithAnOffset(): void
    {
        $form = new IsoDateParser(new FixedInputTimeZone('America/Sao_Paulo'));

        foreach (['2026-12-11T10:00-03:00', '2026-12-11T10:00:30.5Z', '2026-12-11T23:15+05:30'] as $value) {
            $dto = $this->mapped($this->json($value), 'isoDate', 'America/Sao_Paulo');
            $fromForm = $form->parseFormInput($value);

            self::assertInstanceOf(DateTimeImmutable::class, $fromForm);
            self::assertSame($fromForm->format('U.u'), $dto->startsAt->format('U.u'), $value);
        }
    }

    #[Test]
    public function aFieldDtoDateTimeWithoutAnOffsetIsReadInTheInputTimeZoneAsTheFormEngineReadsIt(): void
    {
        $value = '2026-12-11T10:00';
        $zone = 'America/Sao_Paulo';

        // The form engine: the field read from the same DTO accepts the value,
        // and a DATETIME field bounded to exactly 13:00Z proves the instant.
        $field = (new FieldSchemaReader())->read(FieldDateDto::class)[0];
        self::assertSame(FieldType::DateTime, $field->toDefinition()->type);
        $bounded = FieldFactory::datetime('starts_at')->minDate('2026-12-11T13:00Z')->maxDate('2026-12-11T13:00Z');

        $formValidator = new FormValidator(new ConditionEvaluator(), Validation::createValidator(), new ViolationMessages(new ViolationKeyMap()), timeZones: new FixedInputTimeZone($zone));
        self::assertSame([], $formValidator->validate([$field], ['starts_at' => $value]));
        self::assertSame([], $formValidator->validate([$bounded], ['starts_at' => $value]));
        $fromForm = ServerConstraints::parseDate(FieldType::DateTime, $value, new DateTimeZone($zone));
        self::assertInstanceOf(DateTimeImmutable::class, $fromForm);
        self::assertSame('2026-12-11T13:00:00Z', $this->utc($fromForm));

        // The #[Field] DTO mapped by #[MapRequestPayload], whatever the content type: the same instant.
        foreach ([$this->json($value), Request::create('/', 'POST', ['starts_at' => $value])] as $request) {
            $dto = $this->fieldMapped($request, $zone);
            self::assertInstanceOf(DateTimeImmutable::class, $dto->startsAt);
            self::assertSame('2026-12-11T13:00:00Z', $this->utc($dto->startsAt));
            self::assertSame($fromForm->format('U.u'), $dto->startsAt->format('U.u'));
        }

        // An offset still wins over the input time zone.
        $dto = $this->fieldMapped($this->json('2026-12-11T10:00Z'), $zone);
        self::assertInstanceOf(DateTimeImmutable::class, $dto->startsAt);
        self::assertSame('2026-12-11T10:00:00Z', $this->utc($dto->startsAt));
    }

    #[Test]
    public function aFieldDtoDateTimeMappedFromTheQueryStringIsReadInTheInputTimeZone(): void
    {
        $zone = 'America/Sao_Paulo';

        $dto = $this->dispatch(Request::create('/', 'GET', ['starts_at' => '2026-12-11T10:00']), 'fieldDateQuery', $zone)->received[0] ?? null;
        self::assertInstanceOf(FieldDateDto::class, $dto);
        self::assertInstanceOf(DateTimeImmutable::class, $dto->startsAt);
        self::assertSame('2026-12-11T13:00:00Z', $this->utc($dto->startsAt));

        self::assertSame(['starts_at'], array_keys($this->fieldErrors(Request::create('/', 'GET', ['starts_at' => 'next monday']), 'fieldDateQuery', $zone)));
    }

    #[Test]
    public function anInheritedFieldDtoDateTimeIsReadInTheInputTimeZone(): void
    {
        $zone = 'America/Sao_Paulo';

        $dto = $this->dispatch($this->json('2026-12-11T10:00'), 'inheritedFieldDate', $zone)->received[0] ?? null;
        self::assertInstanceOf(InheritedFieldDateDto::class, $dto);
        self::assertInstanceOf(DateTimeImmutable::class, $dto->startsAt);
        self::assertSame('2026-12-11T13:00:00Z', $this->utc($dto->startsAt));
    }

    #[Test]
    public function aFieldDtoDateKeepsTheGrammar(): void
    {
        foreach (['next monday', '11/12/2026', '2026-02-30T10:00', '2026-03-08T02:30'] as $value) {
            self::assertSame(['starts_at'], array_keys($this->fieldErrors($this->json($value), 'fieldDate', 'America/New_York')), $value);
        }
    }

    #[Test]
    public function aPlainPropertyOfTheSameDtoKeepsTheMachineRule(): void
    {
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['synced_at' => '2026-12-11T10:00']));

        self::assertSame(['synced_at'], array_keys($this->fieldErrors($request, 'fieldDate', 'America/Sao_Paulo')));
        self::assertSame(['starts_at'], array_keys($this->fieldErrors($this->json('2026-12-11T10:00'), 'isoDate', 'America/Sao_Paulo')));
    }

    #[Test]
    public function aFieldPropertyWithADeclaredFormatKeepsSymfonysParsing(): void
    {
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['legacy_at' => '11/12/2026 10:00']));
        $dto = $this->fieldMapped($request, 'America/Sao_Paulo');

        self::assertInstanceOf(DateTimeImmutable::class, $dto->legacyAt);
        self::assertSame('2026-12-11 10:00', $dto->legacyAt->format('Y-m-d H:i'));
        self::assertSame('2026-12-11T13:00:00Z', $this->utc($dto->legacyAt));
    }

    /**
     * @param array<string, mixed> $context
     */
    #[Test]
    #[DataProvider('declaredFormats')]
    public function aDeclaredFormatWithoutAnOffsetIsReadInTheInputTimeZone(string $value, array $context, ?string $zone, string $utc): void
    {
        $server = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');

        try {
            $normalizer = new IsoDateTimeNormalizer(timeZones: $zone === null ? null : new FixedInputTimeZone($zone));
            $date = $normalizer->denormalize($value, DateTimeImmutable::class, null, $context);
        } finally {
            date_default_timezone_set($server);
        }

        self::assertSame($utc, $this->utc(DateTimeImmutable::createFromInterface($date)));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, null|string, string}>
     */
    public static function declaredFormats(): iterable
    {
        $local = [DateTimeNormalizer::FORMAT_KEY => 'Y-m-d\TH:i'];

        yield 'the bound zone' => ['2026-12-11T10:00', $local, 'America/Sao_Paulo', '2026-12-11T13:00:00Z'];

        yield 'UTC when none is bound, not the server' => ['2026-12-11T10:00', $local, null, '2026-12-11T10:00:00Z'];

        yield 'the zone of the property wins' => ['2026-07-11T10:00', $local + [DateTimeNormalizer::TIMEZONE_KEY => 'Europe/Lisbon'], 'America/Sao_Paulo', '2026-07-11T09:00:00Z'];

        yield 'the offset of the value wins' => ['2026-12-11T10:00+02:00', [DateTimeNormalizer::FORMAT_KEY => 'Y-m-d\TH:iP'], 'America/Sao_Paulo', '2026-12-11T08:00:00Z'];
    }

    #[Test]
    #[DataProvider('addresses')]
    public function aDateOfAnAddressIsReadInTheInputTimeZone(string $value, string $action, ?string $zone, string $utc): void
    {
        $server = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');

        try {
            $date = $this->dispatch(Request::create('/'), $action, $zone, ['at' => $value])->received[0] ?? null;
        } finally {
            date_default_timezone_set($server);
        }

        self::assertInstanceOf(DateTimeImmutable::class, $date);
        self::assertSame($utc, $this->utc($date));
    }

    /**
     * @return iterable<string, array{string, string, null|string, string}>
     */
    public static function addresses(): iterable
    {
        yield 'the bound zone' => ['2026-12-11T10:00', 'routeDate', 'America/Sao_Paulo', '2026-12-11T13:00:00Z'];

        yield 'UTC when none is bound, not the server' => ['2026-12-11T10:00', 'routeDate', null, '2026-12-11T10:00:00Z'];

        yield 'the offset of the value wins' => ['2026-12-11T10:00+02:00', 'routeDate', 'America/Sao_Paulo', '2026-12-11T08:00:00Z'];

        yield 'a day' => ['2026-12-11', 'routeDate', 'America/Sao_Paulo', '2026-12-11T03:00:00Z'];

        yield 'February 29 of a year that has it' => ['2028-02-29', 'routeDate', null, '2028-02-29T00:00:00Z'];

        yield 'a day whose midnight the clock skipped' => ['2018-11-04', 'routeDate', 'America/Sao_Paulo', '2018-11-04T03:00:00Z'];

        yield 'a timestamp' => ['86400', 'routeDate', 'America/Sao_Paulo', '1970-01-02T00:00:00Z'];

        yield 'a declared format' => ['2026-12-11 10:00', 'routeDateFormat', 'America/Sao_Paulo', '2026-12-11T13:00:00Z'];
    }

    #[Test]
    #[DataProvider('addressesOfNoDate')]
    public function aDateOfAnAddressThatDoesNotExistIsNotFound(string $value, string $action, ?string $zone = null): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->dispatch(Request::create('/'), $action, $zone, ['at' => $value]);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: string}>
     */
    public static function addressesOfNoDate(): iterable
    {
        yield 'a day' => ['2026-02-30', 'routeDate'];

        yield 'February 29 of a year that has none' => ['2026-02-29', 'routeDate'];

        yield 'a day with a time' => ['2026-02-30T10:00', 'routeDate'];

        yield 'a day with an offset' => ['2026-02-30T10:00Z', 'routeDate'];

        yield 'a day in the format of a database' => ['2026-04-31 10:00:00', 'routeDate'];

        yield 'a day with the month in words' => ['30 February 2026', 'routeDate'];

        yield 'a month' => ['2026-13-01', 'routeDate'];

        yield 'an hour' => ['2026-02-01T25:00', 'routeDate'];

        yield 'an hour that the clock skipped' => ['2026-03-08T02:30', 'routeDate', 'America/New_York'];

        yield 'the attribute with no format' => ['2026-02-30', 'routeDateAttribute'];

        yield 'a declared format' => ['2026-02-30 10:00', 'routeDateFormat'];

        yield 'an argument that may be null' => ['2026-02-30', 'optionalRouteDate'];

        yield 'no date at all' => ['abc', 'routeDate'];
    }

    #[Test]
    public function aDateOfAnAddressMayBeMissingWhenTheArgumentAllows(): void
    {
        self::assertSame([null], $this->dispatch(Request::create('/'), 'optionalRouteDate', null, ['at' => null])->received);
        self::assertSame([null], $this->dispatch(Request::create('/'), 'optionalRouteDate', null, ['at' => ''])->received);
    }

    #[Test]
    public function aDeclaredFormatKeepsSymfonysParsing(): void
    {
        // DateFormatMappingTest covers `#[Context]`; here the output side: RFC 3339 with an offset.
        $dto = $this->mapped($this->json('2026-12-11T10:00-03:00'));

        self::assertSame('2026-12-11T10:00:00-03:00', $dto->startsAt->format(DATE_RFC3339));
    }

    #[Test]
    public function aContextTimeZoneExpressesTheInstantInThatZoneWithoutChangingIt(): void
    {
        $normalizer = new IsoDateTimeNormalizer(timeZones: new FixedInputTimeZone('America/Sao_Paulo'));

        foreach (['Asia/Tokyo', new DateTimeZone('Asia/Tokyo')] as $zone) {
            $context = [DateTimeNormalizer::TIMEZONE_KEY => $zone];

            $instant = $normalizer->denormalize('2026-12-11T10:00-03:00', DateTimeImmutable::class, null, $context);
            self::assertSame('2026-12-11T22:00:00+09:00', $instant->format(DATE_RFC3339));

            // The calendar date is still read in the input time zone, not in the context one.
            $date = $normalizer->denormalize('2026-12-11', DateTimeImmutable::class, null, $context);
            self::assertSame('2026-12-11T12:00:00+09:00', $date->format(DATE_RFC3339));
        }

        $mutable = $normalizer->denormalize('2026-12-11T10:00Z', DateTime::class, null, [DateTimeNormalizer::TIMEZONE_KEY => 'Asia/Tokyo']);
        self::assertInstanceOf(DateTime::class, $mutable);
        self::assertSame('2026-12-11T19:00:00+09:00', $mutable->format(DATE_RFC3339));
    }

    private function json(mixed $value): Request
    {
        return Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['starts_at' => $value]));
    }

    private function mapped(Request $request, string $action = 'isoDate', ?string $zone = null): IsoDateDto
    {
        $dto = $this->dispatch($request, $action, $zone)->received[0] ?? null;
        self::assertInstanceOf(IsoDateDto::class, $dto);

        return $dto;
    }

    private function fieldMapped(Request $request, string $zone): FieldDateDto
    {
        $dto = $this->dispatch($request, 'fieldDate', $zone)->received[0] ?? null;
        self::assertInstanceOf(FieldDateDto::class, $dto);

        return $dto;
    }

    /**
     * @return array<string, mixed>
     */
    private function fieldErrors(Request $request, string $action = 'isoDate', ?string $zone = null): array
    {
        try {
            $this->dispatch($request, $action, $zone);
            self::fail('The date must be refused.');
        } catch (HttpException $httpException) {
            self::assertSame(422, $httpException->getStatusCode());
            $event = new ExceptionEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $httpException);
            (new ValidationFailedListener(new ValidationErrorBag(new ViolationKeyMap())))->onKernelException($event);

            $converted = $event->getThrowable();
            self::assertInstanceOf(MiddagValidationException::class, $converted);

            return $converted->errors();
        }
    }

    /**
     * @param array<string, mixed> $attributes the values of the route
     */
    private function dispatch(Request $request, string $action, ?string $zone, array $attributes = []): ProbeController
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container) use ($zone): void {
            $container->register(ProbeController::class, ProbeController::class)->addTag('controller.service_arguments');

            if ($zone !== null) {
                $container->register(InputTimeZoneProviderInterface::class, FixedInputTimeZone::class)->setArguments([$zone]);
            }
        });

        $harness->handle($request, ProbeController::class . '::' . $action, $attributes);

        $probe = $harness->container->get(ProbeController::class);
        self::assertInstanceOf(ProbeController::class, $probe);

        return $probe;
    }

    private function utc(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
