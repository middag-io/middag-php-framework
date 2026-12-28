<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus;

use DateTimeImmutable;
use DateTimeZone;
use Middag\Framework\Bus\Schedule\PlaceHourTrigger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The hour of a place on the days when its clock changes. In New York it jumped
 * from 02:00 to 03:00 on 2026-03-08, and went back from 02:00 to 01:00 on
 * 2026-11-01.
 *
 * @internal
 */
#[CoversClass(PlaceHourTrigger::class)]
final class PlaceHourTriggerTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('hours')]
    public function eachHourOfThePlaceRunsOnce(string $cron, string $timezone, string $from, array $expected): void
    {
        $trigger = PlaceHourTrigger::cron($cron, new stdClass(), $timezone)->getTrigger();
        $run = new DateTimeImmutable($from);
        $runs = [];

        foreach ($expected as $_) {
            $run = $trigger->getNextRunDate($run);
            self::assertNotNull($run);
            $runs[] = $run->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i\Z');
        }

        self::assertSame($expected, $runs);
    }

    /**
     * @return iterable<string, array{string, string, string, list<string>}>
     */
    public static function hours(): iterable
    {
        yield 'an hour that does not exist runs at the change' => ['30 2 * * *', 'America/New_York', '2026-03-07T12:00Z', ['2026-03-08T07:00Z', '2026-03-09T06:30Z']];

        yield 'the first minute that does not exist is the change itself' => ['0 2 * * *', 'America/New_York', '2026-03-07T12:00Z', ['2026-03-08T07:00Z', '2026-03-09T06:00Z']];

        yield 'two that do not exist give one run' => ['0,30 2 * * *', 'America/New_York', '2026-03-07T12:00Z', ['2026-03-08T07:00Z', '2026-03-09T06:00Z']];

        yield 'an hour after the change is not touched' => ['30 3 * * *', 'America/New_York', '2026-03-07T12:00Z', ['2026-03-08T07:30Z', '2026-03-09T07:30Z']];

        yield 'another day of the week has nothing at the change' => ['30 2 * * 1', 'America/New_York', '2026-03-07T12:00Z', ['2026-03-09T06:30Z']];

        yield 'an hour that comes twice runs once' => ['30 1 * * *', 'America/New_York', '2026-10-31T12:00Z', ['2026-11-01T05:30Z', '2026-11-02T06:30Z']];

        yield 'also when the process starts between the two' => ['30 1 * * *', 'America/New_York', '2026-11-01T06:10Z', ['2026-11-02T06:30Z']];

        yield 'an hour before and one after the clock went back' => ['30 1,2 * * *', 'America/New_York', '2026-11-01T05:40Z', ['2026-11-01T07:30Z', '2026-11-02T06:30Z']];

        yield 'the skipped hour and the next one are the same moment' => ['0 2,3 * * *', 'America/New_York', '2026-03-07T12:00Z', ['2026-03-08T07:00Z', '2026-03-09T06:00Z']];

        yield 'a change at midnight' => ['30 0 * * *', 'Africa/Cairo', '2026-04-23T12:00Z', ['2026-04-23T22:00Z', '2026-04-24T21:30Z']];

        yield 'an hour after the clock went back is not touched' => ['0 2 * * *', 'America/New_York', '2026-10-31T12:00Z', ['2026-11-01T07:00Z']];

        yield 'an interval runs in each hour that passes' => ['*/30 * * * *', 'America/New_York', '2026-11-01T05:10Z', ['2026-11-01T05:30Z', '2026-11-01T06:00Z', '2026-11-01T06:30Z', '2026-11-01T07:00Z']];

        yield 'a place that is not the one of the server' => ['30 2 * * *', 'America/New_York', '2026-07-01T00:00Z', ['2026-07-01T06:30Z']];

        yield 'a zone that is only an offset' => ['30 2 * * *', '-03:00', '2026-07-01T00:00Z', ['2026-07-01T05:30Z']];

        yield 'UTC' => ['30 2 * * *', 'UTC', '2026-03-08T00:00Z', ['2026-03-08T02:30Z', '2026-03-09T02:30Z']];
    }

    #[Test]
    public function theZoneStillTellsTwoSchedulesApart(): void
    {
        $message = new stdClass();

        self::assertNotSame(
            PlaceHourTrigger::cron('30 2 * * *', $message, 'America/New_York')->getId(),
            PlaceHourTrigger::cron('30 2 * * *', $message, 'America/Sao_Paulo')->getId(),
        );
    }
}
