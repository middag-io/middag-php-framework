<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Shared\Date;

use DateTimeImmutable;
use DateTimeZone;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;
use Middag\Framework\Shared\Date\IsoDateGrammar;
use Middag\Framework\Shared\Date\IsoDateParser;
use Middag\Framework\Shared\Date\UtcInputTimeZoneProvider;
use Middag\Framework\Tests\Shared\Fixture\FixedInputTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The date input rule: ISO 8601 only, an offset required for a machine
 * date-time, and the input time zone for a form date-time without one.
 *
 * @internal
 */
#[CoversClass(IsoDateParser::class)]
#[CoversClass(IsoDateGrammar::class)]
#[CoversClass(UtcInputTimeZoneProvider::class)]
final class IsoDateParserTest extends TestCase
{
    #[Test]
    #[DataProvider('acceptedWithOffset')]
    public function anAcceptedValueIsTheSameInstantForAMachineAndAForm(string $input, string $utc): void
    {
        $parser = $this->parser('America/Sao_Paulo');
        $api = $parser->parseApiInput($input);
        $form = $parser->parseFormInput($input);

        if (strlen($input) === 10) {
            // A calendar date is 00:00 in the input time zone.
            self::assertInstanceOf(DateTimeImmutable::class, $api);
            self::assertSame('2026-12-11T03:00:00.000000Z', $this->utc($api));
            self::assertSame('2026-12-11T00:00:00-03:00', $api->format(DATE_RFC3339));
            $api = (new IsoDateParser())->parseApiInput($input);
            $form = (new IsoDateParser())->parseFormInput($input);
        }

        self::assertInstanceOf(DateTimeImmutable::class, $api);
        self::assertInstanceOf(DateTimeImmutable::class, $form);
        self::assertSame($utc, $this->utc($api));
        self::assertSame($this->utc($api), $this->utc($form));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function acceptedWithOffset(): iterable
    {
        yield 'calendar date' => ['2026-12-11', '2026-12-11T00:00:00.000000Z'];

        yield 'minutes, Z' => ['2026-12-11T10:00Z', '2026-12-11T10:00:00.000000Z'];

        yield 'minutes, offset' => ['2026-12-11T10:00-03:00', '2026-12-11T13:00:00.000000Z'];

        yield 'seconds, offset' => ['2026-12-11T10:00:30+01:00', '2026-12-11T09:00:30.000000Z'];

        yield 'fraction, Z' => ['2026-12-11T10:00:30.5Z', '2026-12-11T10:00:30.500000Z'];

        yield 'milliseconds, Z' => ['2026-12-11T10:00:30.123Z', '2026-12-11T10:00:30.123000Z'];

        yield 'nanoseconds kept to the microsecond' => ['2026-12-11T10:00:30.123456789Z', '2026-12-11T10:00:30.123456Z'];

        yield 'leap day' => ['2028-02-29T23:59:59Z', '2028-02-29T23:59:59.000000Z'];
    }

    #[Test]
    #[DataProvider('refused')]
    public function aRefusedValueIsNullForBoth(mixed $input): void
    {
        $parser = $this->parser('America/Sao_Paulo');

        self::assertNull($parser->parseApiInput($input));
        self::assertNull($parser->parseFormInput($input));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function refused(): iterable
    {
        yield 'relative text' => ['next monday'];

        yield 'tomorrow' => ['tomorrow'];

        yield 'relative offset' => ['+1 day'];

        yield 'now' => ['now'];

        yield 'slash, day first' => ['11/12/2026'];

        yield 'slash, year first' => ['2026/12/11'];

        yield 'two-digit year' => ['26-12-11'];

        yield 'five-digit year' => ['02026-12-11'];

        yield 'no leading zero' => ['2026-1-5'];

        yield 'impossible day' => ['2026-02-30'];

        yield 'impossible month' => ['2026-13-01'];

        yield 'year zero' => ['0000-01-01'];

        yield 'hour 24' => ['2026-12-11T24:00Z'];

        yield 'minute 60' => ['2026-12-11T10:60Z'];

        yield 'leap second' => ['2026-12-11T10:00:60Z'];

        yield 'space separator' => ['2026-12-11 10:00Z'];

        yield 'lower-case t' => ['2026-12-11t10:00Z'];

        yield 'hour only' => ['2026-12-11T10Z'];

        yield 'fraction without seconds' => ['2026-12-11T10:00.5Z'];

        yield 'offset on a calendar date' => ['2026-12-11Z'];

        yield 'offset without a colon' => ['2026-12-11T10:00-0300'];

        yield 'named zone' => ['2026-12-11T10:00 America/Sao_Paulo'];

        yield 'abbreviation' => ['2026-12-11T10:00EST'];

        yield 'offset hour past 23' => ['2026-12-11T10:00+24:00'];

        yield 'trailing newline' => ["2026-12-11\n"];

        yield 'surrounding space' => [' 2026-12-11'];

        yield 'timestamp string' => ['1765447200'];

        yield 'at timestamp' => ['@1765447200'];

        yield 'integer' => [1765447200];

        yield 'float' => [1765447200.5];

        yield 'empty' => [''];

        yield 'null' => [null];

        yield 'array' => [['2026-12-11']];
    }

    #[Test]
    public function aMachineDateTimeWithoutAnOffsetIsRefused(): void
    {
        $parser = new IsoDateParser();

        self::assertNull($parser->parseApiInput('2026-12-11T10:00'));
        self::assertNull($parser->parseApiInput('2026-12-11T10:00:30'));
        self::assertNull($parser->parseApiInput('2026-12-11T10:00:30.250'));
        self::assertSame('2026-12-11T13:00:00.000000Z', $this->utc($parser->parseApiInput('2026-12-11T10:00-03:00')));
    }

    #[Test]
    public function aFormDateTimeWithoutAnOffsetIsReadInTheInputTimeZone(): void
    {
        self::assertSame('2026-12-11T13:00:00.000000Z', $this->utc($this->parser('America/Sao_Paulo')->parseFormInput('2026-12-11T10:00')));
        self::assertSame('2026-12-11T10:00:00.000000Z', $this->utc((new IsoDateParser())->parseFormInput('2026-12-11T10:00')));
    }

    #[Test]
    public function aFormTimeSkippedByADaylightSavingChangeIsRefused(): void
    {
        $newYork = $this->parser('America/New_York');

        self::assertNull($newYork->parseFormInput('2026-03-08T02:30'));
        self::assertNull($newYork->parseFormInput('2026-03-08T02:00:00.5'));
        self::assertSame('2026-03-08T07:30:00.000000Z', $this->utc($newYork->parseFormInput('2026-03-08T03:30')));
        // With an offset the instant exists, whatever the input time zone.
        self::assertSame('2026-03-08T07:30:00.000000Z', $this->utc($newYork->parseFormInput('2026-03-08T02:30-05:00')));
    }

    #[Test]
    public function aRepeatedFormTimeIsTheFirstOfTheTwo(): void
    {
        self::assertSame('2026-11-01T05:30:00.000000Z', $this->utc($this->parser('America/New_York')->parseFormInput('2026-11-01T01:30')));
    }

    #[Test]
    public function aCalendarDateWhoseMidnightIsSkippedIsTheFirstInstantOfThatDay(): void
    {
        $saoPaulo = $this->parser('America/Sao_Paulo');

        // Daylight saving started at 00:00 on 2018-11-04 in Sao Paulo.
        self::assertSame('2018-11-04T03:00:00.000000Z', $this->utc($saoPaulo->parseApiInput('2018-11-04')));
        self::assertNull($saoPaulo->parseFormInput('2018-11-04T00:30'));
    }

    #[Test]
    public function anOffsetWinsOverTheInputTimeZone(): void
    {
        self::assertSame('2026-12-11T10:00:00.000000Z', $this->utc($this->parser('America/Sao_Paulo')->parseFormInput('2026-12-11T10:00Z')));
    }

    #[Test]
    public function theDefaultInputTimeZoneIsUtcAndIgnoresTheServerTimeZone(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');

        try {
            self::assertSame('UTC', (new UtcInputTimeZoneProvider())->inputTimeZone()->getName());
            self::assertSame('2026-12-11T00:00:00.000000Z', $this->utc((new IsoDateParser())->parseApiInput('2026-12-11')));
        } finally {
            date_default_timezone_set($previous);
        }
    }

    #[Test]
    public function theProviderIsAskedOnEveryRead(): void
    {
        $provider = new class implements InputTimeZoneProviderInterface {
            public string $zone = 'UTC';

            public function inputTimeZone(): DateTimeZone
            {
                return new DateTimeZone($this->zone);
            }
        };
        $parser = new IsoDateParser($provider);

        self::assertSame('2026-12-11T10:00:00.000000Z', $this->utc($parser->parseFormInput('2026-12-11T10:00')));

        $provider->zone = 'America/Sao_Paulo';

        self::assertSame('2026-12-11T13:00:00.000000Z', $this->utc($parser->parseFormInput('2026-12-11T10:00')));
    }

    private function parser(string $zone): IsoDateParser
    {
        return new IsoDateParser(new FixedInputTimeZone($zone));
    }

    private function utc(?DateTimeImmutable $date): string
    {
        self::assertInstanceOf(DateTimeImmutable::class, $date);

        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
