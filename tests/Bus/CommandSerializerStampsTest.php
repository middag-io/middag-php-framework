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
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Context\FirstDispatchStamp;
use Middag\Framework\Bus\Context\Impersonation;
use Middag\Framework\Bus\Context\RequestIdStamp;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Bus\Schedule\TurnStamp;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * The closed stamp list of FW-008 (Serialization): the stamps that the
 * official retry and failure listeners add survive a serialized transport,
 * with the types they were written with.
 *
 * @internal
 */
#[CoversClass(CommandSerializer::class)]
final class CommandSerializerStampsTest extends TestCase
{
    private CommandSerializer $serializer;

    protected function setUp(): void
    {
        $this->serializer = new CommandSerializer();
    }

    #[Test]
    public function theTurnOfARecurringCommandComesBackAndABadOneLosesNoWork(): void
    {
        $encoded = $this->serializer->encode(new Envelope(new RecordCommand('x'), [new TurnStamp('0a1b2c3d', '0123456789abcdef')]));

        self::assertEquals(new TurnStamp('0a1b2c3d', '0123456789abcdef'), $this->serializer->decode($encoded)->last(TurnStamp::class));

        $encoded['headers']['X-Message-Stamp-turn'] = '[{"id":"../x","number":7}]';
        $decoded = $this->serializer->decode($encoded);

        self::assertNotInstanceOf(TurnStamp::class, $decoded->last(TurnStamp::class));
        self::assertEquals(new RecordCommand('x'), $decoded->getMessage());
    }

    #[Test]
    public function everyStampOfTheListIsWrittenUnderItsAlias(): void
    {
        $encoded = $this->serializer->encode(new Envelope(new RecordCommand('x'), [
            new RedeliveryStamp(1),
            new DelayStamp(1000),
            new ErrorDetailsStamp(RuntimeException::class, 1, 'down'),
            new SentToFailureTransportStamp('async'),
            new TransportNamesStamp(['async']),
            new BusNameStamp('messenger.bus.default'),
            new UserContextStamp(7),
            new FirstDispatchStamp(1_000),
            new RequestIdStamp('r-1'),
            new TurnStamp('0a1b2c3d', '0123456789abcdef'),
            new HandledStamp('result', 'Handler::__invoke'),
        ]));

        self::assertSame([
            'type',
            'X-Message-Stamp-redelivery',
            'X-Message-Stamp-delay',
            'X-Message-Stamp-error-details',
            'X-Message-Stamp-sent-to-failure-transport',
            'X-Message-Stamp-transport-names',
            'X-Message-Stamp-bus-name',
            'X-Message-Stamp-user-context',
            'X-Message-Stamp-first-dispatch',
            'X-Message-Stamp-request-id',
            'X-Message-Stamp-turn',
            'X-Message-Stamp-handled',
        ], array_keys($encoded['headers']));
    }

    #[Test]
    public function theIdOfTheRequestRoundTrips(): void
    {
        self::assertSame('r-1', $this->roundTrip(new RequestIdStamp('r-1'))->last(RequestIdStamp::class)?->id());
    }

    #[Test]
    public function anIdOfARequestThatIsNotOneIsDroppedAndTheWorkIsKept(): void
    {
        $encoded = $this->serializer->encode(new Envelope(new RecordCommand('x')));

        foreach (['[{"id":"x\n{}"}]', '[{"id":7}]', '[{}]', '[{"id":"' . str_repeat('a', 65) . '"}]'] as $header) {
            $encoded['headers']['X-Message-Stamp-request-id'] = $header;
            $decoded = $this->serializer->decode($encoded);

            self::assertInstanceOf(RecordCommand::class, $decoded->getMessage());
            self::assertNull($decoded->last(RequestIdStamp::class));
        }
    }

    #[Test]
    public function theRetryStampsRoundTrip(): void
    {
        $redeliveredAt = new DateTimeImmutable('2026-01-15T10:30:00+00:00');

        $decoded = $this->roundTrip(new RedeliveryStamp(3, $redeliveredAt), new DelayStamp(4000));

        $redelivery = $decoded->last(RedeliveryStamp::class);
        self::assertInstanceOf(RedeliveryStamp::class, $redelivery);
        self::assertSame(3, $redelivery->getRetryCount());
        self::assertSame($redeliveredAt->format(DATE_ATOM), $redelivery->getRedeliveredAt()->format(DATE_ATOM));

        $delay = $decoded->last(DelayStamp::class);
        self::assertInstanceOf(DelayStamp::class, $delay);
        self::assertSame(4000, $delay->getDelay());
    }

    #[Test]
    public function theFailureStampsRoundTrip(): void
    {
        $decoded = $this->roundTrip(
            new ErrorDetailsStamp(RuntimeException::class, 42, 'the handler is down'),
            new SentToFailureTransportStamp('async'),
        );

        $details = $decoded->last(ErrorDetailsStamp::class);
        self::assertInstanceOf(ErrorDetailsStamp::class, $details);
        self::assertSame(RuntimeException::class, $details->getExceptionClass());
        self::assertSame(42, $details->getExceptionCode());
        self::assertSame('the handler is down', $details->getExceptionMessage());

        self::assertSame('async', $decoded->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName());
    }

    #[Test]
    public function theRoutingStampsRoundTrip(): void
    {
        $decoded = $this->roundTrip(
            new TransportNamesStamp(['async', 'audit']),
            new BusNameStamp('messenger.bus.default'),
        );

        self::assertSame(['async', 'audit'], $decoded->last(TransportNamesStamp::class)?->getTransportNames());
        self::assertSame('messenger.bus.default', $decoded->last(BusNameStamp::class)?->getBusName());
    }

    #[Test]
    public function intAndStringIdsKeepTheTypeTheyWereWrittenWith(): void
    {
        foreach ([1, '1', 0, '0', 'E_FAIL'] as $code) {
            $details = $this->roundTrip(new ErrorDetailsStamp(RuntimeException::class, $code, 'm'))->last(ErrorDetailsStamp::class);
            self::assertSame($code, $details?->getExceptionCode());
        }

        foreach ([1, '1', null, '0190d5b4-7a33-7c2e-9f3e-5b7d2c1a8e44'] as $userId) {
            $stamp = $this->roundTrip(new UserContextStamp($userId))->last(UserContextStamp::class);
            self::assertSame($userId, $stamp?->getUserId());
        }
    }

    #[Test]
    public function theTwoNamesAndTheLimitRoundTrip(): void
    {
        foreach ([[7, ['course' => 3, 'unit' => 'north']], ['0190d5b4', []]] as [$actorId, $limit]) {
            $stamp = $this->roundTrip(new UserContextStamp(42, new Impersonation($actorId, $limit)))->last(UserContextStamp::class);

            self::assertSame(42, $stamp?->getUserId());
            self::assertSame($actorId, $stamp->getImpersonation()?->actorId);
            self::assertSame($limit, $stamp->getImpersonation()->limit);
        }

        $encoded = $this->serializer->encode(new Envelope(new RecordCommand('x'), [new UserContextStamp(42)]));
        self::assertSame('[{"userId":42}]', $encoded['headers']['X-Message-Stamp-user-context'], 'the row of a user who acts for themselves does not change');
    }

    #[Test]
    #[DataProvider('brokenImpersonations')]
    public function aRowThatLostPartOfTheLimitIsRefused(string $header): void
    {
        $encoded = $this->serializer->encode(new Envelope(new RecordCommand('x'), []));
        $encoded['headers']['X-Message-Stamp-user-context'] = $header;

        $this->expectException(MessageDecodingFailedException::class);

        $this->serializer->decode($encoded);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function brokenImpersonations(): iterable
    {
        yield 'no limit' => ['[{"userId":42,"actorId":7}]'];

        yield 'a limit and nobody who acts' => ['[{"userId":42,"limit":{"course":3}}]'];

        yield 'a limit that is not of identifiers' => ['[{"userId":42,"actorId":7,"limit":{"course":[3]}}]'];

        yield 'a limit with no name' => ['[{"userId":42,"actorId":7,"limit":[3]}]'];

        yield 'nobody to act as' => ['[{"userId":null,"actorId":7,"limit":{}}]'];
    }

    #[Test]
    public function onlyTheLastFirstDispatchIsWritten(): void
    {
        $decoded = $this->roundTrip(new FirstDispatchStamp(1_000), new FirstDispatchStamp(1_600));

        self::assertCount(1, $decoded->all(FirstDispatchStamp::class));
        self::assertSame(1_600, $decoded->last(FirstDispatchStamp::class)?->at());
    }

    #[Test]
    public function errorDetailsCarryNoTrace(): void
    {
        $exception = new RuntimeException('secret path in /var/www/app/src/Handler.php', 3);
        $stamp = new ErrorDetailsStamp(RuntimeException::class, 3, $exception->getMessage(), FlattenException::createFromThrowable($exception));

        self::assertNotNull($stamp->getFlattenException());

        $encoded = $this->serializer->encode(new Envelope(new RecordCommand('x'), [$stamp]));
        $header = $encoded['headers']['X-Message-Stamp-error-details'];

        self::assertStringNotContainsString('trace', $header);
        self::assertStringNotContainsString('Handler.php:', $header);
        self::assertSame(['exceptionClass', 'exceptionCode', 'exceptionMessage'], array_keys(json_decode($header, true)[0]));

        $decoded = $this->serializer->decode($encoded)->last(ErrorDetailsStamp::class);

        self::assertNull($decoded?->getFlattenException());
    }

    #[Test]
    public function handledKeepsTheHandlerNameAndNotTheResult(): void
    {
        $encoded = $this->serializer->encode(new Envelope(new RecordCommand('x'), [
            new HandledStamp('a result that must stay in the process', 'App\Handler::__invoke'),
            new HandledStamp(['other'], 'App\Other::__invoke'),
        ]));

        self::assertStringNotContainsString('a result', $encoded['headers']['X-Message-Stamp-handled']);

        $handled = $this->serializer->decode($encoded)->all(HandledStamp::class);

        self::assertCount(2, $handled);
        self::assertSame('App\Handler::__invoke', $handled[0]->getHandlerName());
        self::assertSame('App\Other::__invoke', $handled[1]->getHandlerName());
        self::assertNull($handled[0]->getResult());
        self::assertNull($handled[1]->getResult());
    }

    #[Test]
    public function aStampWithAFieldOfTheWrongTypeIsAnUndecodableRow(): void
    {
        $bad = [
            'redelivery' => '[{"retryCount":"3"}]',
            'delay' => '[{"delay":-1}]',
            'error-details' => '[{"exceptionClass":"X","exceptionCode":[1],"exceptionMessage":"m"}]',
            'sent-to-failure-transport' => '[{"originalReceiverName":""}]',
            'transport-names' => '[{"transportNames":"async"}]',
            'bus-name' => '[{"busName":null}]',
            'handled' => '[{"handlerName":7}]',
        ];

        foreach ($bad as $alias => $header) {
            try {
                $this->serializer->decode([
                    'headers' => ['type' => RecordCommand::class, 'X-Message-Stamp-' . $alias => $header],
                    'body' => '{"value":"x"}',
                ]);
                self::fail('The stamp ' . $alias . ' with a bad field must not decode.');
            } catch (MessageDecodingFailedException $e) {
                self::assertStringContainsString('stamp headers', $e->getMessage());
            }
        }
    }

    #[Test]
    public function aNegativeDelayFromDelayUntilInThePastRoundTripsAsZero(): void
    {
        $encoded = $this->serializer->encode(new Envelope(new RecordCommand('x'), [new DelayStamp(-3_600_000)]));
        $decoded = $this->serializer->decode($encoded);

        $delay = $decoded->last(DelayStamp::class);
        self::assertInstanceOf(DelayStamp::class, $delay);
        self::assertSame(0, $delay->getDelay());
    }

    #[Test]
    public function aCraftedNonIntegerOrNegativeDelayHeaderIsStillRefused(): void
    {
        foreach (['[{"delay":"1000"}]', '[{"delay":1.5}]', '[{"delay":null}]', '[{"delay":-3600000}]', '[{}]'] as $header) {
            try {
                $this->serializer->decode([
                    'headers' => ['type' => RecordCommand::class, 'X-Message-Stamp-delay' => $header],
                    'body' => '{"value":"x"}',
                ]);
                self::fail('The delay header ' . $header . ' must not decode.');
            } catch (MessageDecodingFailedException $e) {
                self::assertStringContainsString('stamp headers', $e->getMessage());
            }
        }
    }

    private function roundTrip(object ...$stamps): Envelope
    {
        return $this->serializer->decode($this->serializer->encode(new Envelope(new RecordCommand('x'), $stamps)));
    }
}
