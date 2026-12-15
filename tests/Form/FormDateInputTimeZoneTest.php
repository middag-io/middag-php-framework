<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form;

use DateTimeImmutable;
use DateTimeZone;
use Middag\Framework\Form\ConditionEvaluator;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Validation\ServerConstraints;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;
use Middag\Framework\Shared\Date\IsoDateParser;
use Middag\Framework\Shared\Date\UtcInputTimeZoneProvider;
use Middag\Framework\Tests\Fixture\Container\PublishForTestPass;
use Middag\Framework\Tests\Shared\Fixture\FixedInputTimeZone;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Shared\Enum\FieldType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Validation;

/**
 * The date input rule on the form engine (a form a person fills in): a DATE or
 * DATETIME value is ISO 8601, a date-time without an offset is read in the
 * input time zone the plugin or the adapter binds (UTC by default), and the
 * request has no say in that zone.
 *
 * @internal
 */
#[CoversClass(FormValidator::class)]
#[CoversClass(ServerConstraints::class)]
final class FormDateInputTimeZoneTest extends TestCase
{
    #[Test]
    #[DataProvider('acceptedDateTimes')]
    public function aDateTimeFieldAcceptsTheIsoForms(string $value): void
    {
        self::assertSame([], $this->validator('UTC')->validate([FieldFactory::datetime('starts_at')], ['starts_at' => $value]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptedDateTimes(): iterable
    {
        yield 'minutes' => ['2026-12-11T10:00'];

        yield 'seconds' => ['2026-12-11T10:00:30'];

        yield 'fraction' => ['2026-12-11T10:00:30.250'];

        yield 'Z' => ['2026-12-11T10:00Z'];

        yield 'offset' => ['2026-12-11T10:00-03:00'];
    }

    #[Test]
    #[DataProvider('refused')]
    public function aValueOutsideTheRuleIsAFieldError(FieldType $type, string $value): void
    {
        $field = $type === FieldType::Date ? FieldFactory::date('starts_at') : FieldFactory::datetime('starts_at');

        self::assertSame(['starts_at'], array_keys($this->validator('UTC')->validate([$field], ['starts_at' => $value])));
    }

    /**
     * @return iterable<string, array{FieldType, string}>
     */
    public static function refused(): iterable
    {
        yield 'datetime: relative text' => [FieldType::DateTime, 'next monday'];

        yield 'datetime: slash' => [FieldType::DateTime, '11/12/2026 10:00'];

        yield 'datetime: calendar date only' => [FieldType::DateTime, '2026-12-11'];

        yield 'datetime: impossible date' => [FieldType::DateTime, '2026-02-30T10:00'];

        yield 'datetime: impossible time' => [FieldType::DateTime, '2026-12-11T24:00'];

        yield 'datetime: two-digit year' => [FieldType::DateTime, '26-12-11T10:00'];

        yield 'date: relative text' => [FieldType::Date, 'tomorrow'];

        yield 'date: slash' => [FieldType::Date, '11/12/2026'];

        yield 'date: impossible date' => [FieldType::Date, '2026-02-30'];

        yield 'date: a time' => [FieldType::Date, '2026-12-11T10:00'];
    }

    #[Test]
    public function aDateTimeWithoutAnOffsetIsReadInTheBoundInputTimeZone(): void
    {
        // 2026-12-11T10:00 in America/Sao_Paulo is 13:00Z.
        $field = FieldFactory::datetime('starts_at')->minDate('2026-12-11T13:00Z');
        $saoPaulo = $this->validator('America/Sao_Paulo');

        self::assertSame([], $saoPaulo->validate([$field], ['starts_at' => '2026-12-11T10:00']));
        self::assertSame(['starts_at'], array_keys($saoPaulo->validate([$field], ['starts_at' => '2026-12-11T09:59'])));

        // The same input read in UTC is before the bound.
        self::assertSame(['starts_at'], array_keys($this->validator('UTC')->validate([$field], ['starts_at' => '2026-12-11T10:00'])));

        self::assertEquals(
            new DateTimeImmutable('2026-12-11T13:00:00Z'),
            ServerConstraints::parseDate(FieldType::DateTime, '2026-12-11T10:00', new DateTimeZone('America/Sao_Paulo')),
        );
    }

    #[Test]
    public function aBoundWithoutAnOffsetIsReadInTheInputTimeZoneToo(): void
    {
        $field = FieldFactory::date('due_on')->minDate('2026-12-11');
        $saoPaulo = $this->validator('America/Sao_Paulo');

        self::assertSame([], $saoPaulo->validate([$field], ['due_on' => '2026-12-11']));
        self::assertSame(['due_on'], array_keys($saoPaulo->validate([$field], ['due_on' => '2026-12-10'])));
    }

    #[Test]
    public function anOffsetInTheValueWinsOverTheInputTimeZone(): void
    {
        $field = FieldFactory::datetime('starts_at')->minDate('2026-12-11T13:00Z');

        self::assertSame(['starts_at'], array_keys($this->validator('America/Sao_Paulo')->validate([$field], ['starts_at' => '2026-12-11T10:00Z'])));
    }

    #[Test]
    public function thePostedValuesCannotChooseTheTimeZone(): void
    {
        $field = FieldFactory::datetime('starts_at')->minDate('2026-12-11T13:00Z');
        $posted = ['starts_at' => '2026-12-11T10:00', 'timezone' => 'UTC', 'tz' => 'UTC', 'time_zone' => 'UTC'];

        self::assertSame([], $this->validator('America/Sao_Paulo')->validate([$field], $posted));
    }

    #[Test]
    public function theFormAndTheDtoReadTheSameInstantForTheSameInputWithAnOffset(): void
    {
        $parser = new IsoDateParser(new FixedInputTimeZone('America/Sao_Paulo'));

        foreach (['2026-12-11T10:00-03:00', '2026-12-11T10:00:30.5Z'] as $value) {
            self::assertEquals($parser->parseApiInput($value), ServerConstraints::parseDate(FieldType::DateTime, $value, new DateTimeZone('America/Sao_Paulo')), $value);
            self::assertEquals($parser->parseApiInput($value), $parser->parseFormInput($value), $value);
        }
    }

    #[Test]
    public function theDefaultsBindUtcAndAHostBindingWins(): void
    {
        $container = new ContainerBuilder();
        FrameworkDefaults::register($container);
        PublishForTestPass::publish($container, InputTimeZoneProviderInterface::class, IsoDateParser::class);
        $container->compile();

        self::assertInstanceOf(UtcInputTimeZoneProvider::class, $container->get(InputTimeZoneProviderInterface::class));
        self::assertInstanceOf(IsoDateParser::class, $container->get(IsoDateParser::class));

        $container = new ContainerBuilder();
        $container->register(InputTimeZoneProviderInterface::class, FixedInputTimeZone::class)->setArguments(['America/Sao_Paulo']);
        FrameworkDefaults::register($container);
        PublishForTestPass::publish($container, InputTimeZoneProviderInterface::class, IsoDateParser::class, FormValidator::class);
        $container->compile();

        $parser = $container->get(IsoDateParser::class);
        self::assertInstanceOf(IsoDateParser::class, $parser);
        self::assertEquals(new DateTimeImmutable('2026-12-11T13:00:00Z'), $parser->parseFormInput('2026-12-11T10:00'));

        $validator = $container->get(FormValidator::class);
        self::assertInstanceOf(FormValidator::class, $validator);
        self::assertSame([], $validator->validate([FieldFactory::datetime('starts_at')->minDate('2026-12-11T13:00Z')], ['starts_at' => '2026-12-11T10:00']));
    }

    private function validator(string $zone): FormValidator
    {
        return new FormValidator(
            new ConditionEvaluator(),
            Validation::createValidator(),
            new ViolationMessages(new ViolationKeyMap()),
            timeZones: new FixedInputTimeZone($zone),
        );
    }
}
