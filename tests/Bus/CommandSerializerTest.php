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
use JsonException;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Fixture\StrictPayloadCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * @internal
 */
#[CoversClass(CommandSerializer::class)]
final class CommandSerializerTest extends TestCase
{
    private CommandSerializer $serializer;

    protected function setUp(): void
    {
        $this->serializer = new CommandSerializer();
    }

    public function testEncodeDecodeRoundTripViaPayload(): void
    {
        $encoded = $this->serializer->encode(new Envelope(new RecordCommand('payload-x')));

        self::assertSame(RecordCommand::class, $encoded['headers']['type']);
        self::assertSame('{"value":"payload-x"}', $encoded['body']);

        $decoded = $this->serializer->decode($encoded)->getMessage();

        self::assertInstanceOf(RecordCommand::class, $decoded);
        self::assertSame('payload-x', $decoded->value);
    }

    public function testDecodeRejectsInvalidEnvelope(): void
    {
        $this->expectException(MessageDecodingFailedException::class);

        $this->serializer->decode(['headers' => ['type' => 'NotACommand'], 'body' => '{}']);
    }

    public function testDecodeRejectsNonStringBody(): void
    {
        $this->expectException(MessageDecodingFailedException::class);

        // Valid command type, but the body is not a string.
        $this->serializer->decode(['headers' => ['type' => RecordCommand::class], 'body' => 42]);
    }

    public function testDecodeRejectsNonArrayPayload(): void
    {
        $this->expectException(MessageDecodingFailedException::class);
        $this->expectExceptionMessage('non-array command payload');

        // Valid JSON, but it decodes to a scalar rather than a payload map.
        $this->serializer->decode(['headers' => ['type' => RecordCommand::class], 'body' => '"just a string"']);
    }

    public function testDecodeWrapsMalformedJsonBody(): void
    {
        try {
            $this->serializer->decode(['headers' => ['type' => RecordCommand::class], 'body' => '{"value": ']);
            self::fail('A truncated JSON body must not decode.');
        } catch (MessageDecodingFailedException $messageDecodingFailedException) {
            self::assertStringContainsString('as JSON', $messageDecodingFailedException->getMessage());
            self::assertInstanceOf(JsonException::class, $messageDecodingFailedException->getPrevious());
        }
    }

    public function testDecodeWrapsMalformedStampHeaderJson(): void
    {
        $this->expectException(MessageDecodingFailedException::class);
        $this->expectExceptionMessage('stamp headers');

        $this->serializer->decode([
            'headers' => [
                'type' => RecordCommand::class,
                'X-Message-Stamp-redelivery' => '[{"retryCount": ',
            ],
            'body' => '{"value":"payload-x"}',
        ]);
    }

    public function testDecodeWrapsWhateverFromPayloadThrows(): void
    {
        try {
            $this->serializer->decode(['headers' => ['type' => StrictPayloadCommand::class], 'body' => '{"other":1}']);
            self::fail('A payload the command refuses must not decode.');
        } catch (MessageDecodingFailedException $messageDecodingFailedException) {
            self::assertStringContainsString(StrictPayloadCommand::class, $messageDecodingFailedException->getMessage());
            self::assertInstanceOf(MiddagValidationException::class, $messageDecodingFailedException->getPrevious());
        }
    }

    public function testDecodeFailureSaysWhatCouldNotBeRead(): void
    {
        try {
            $this->serializer->decode(['headers' => ['type' => 'NotACommand'], 'body' => '{}']);
            self::fail('An unresolvable type must not decode.');
        } catch (MessageDecodingFailedException $messageDecodingFailedException) {
            // The raw row is not attached: the exception's 4th constructor argument
            // only exists from symfony/messenger 8.1 and this package allows ^7.4.
            self::assertStringContainsString('missing or invalid type/body', $messageDecodingFailedException->getMessage());
        }
    }

    public function testEncodeRejectsNonCommandMessage(): void
    {
        $this->expectException(MiddagInfrastructureException::class);
        $this->expectExceptionMessage('only encodes');

        $this->serializer->encode(new Envelope(new stdClass()));
    }

    public function testEncodeDecodeRoundTripPreservesWhitelistedStamps(): void
    {
        $redeliveredAt = new DateTimeImmutable('2026-01-15T10:30:00+00:00');
        $envelope = new Envelope(new RecordCommand('payload-x'), [
            new RedeliveryStamp(3, $redeliveredAt),
            new BusNameStamp('command.bus'),
        ]);

        $encoded = $this->serializer->encode($envelope);

        self::assertArrayHasKey('X-Message-Stamp-redelivery', $encoded['headers']);
        self::assertArrayHasKey('X-Message-Stamp-bus-name', $encoded['headers']);

        $decoded = $this->serializer->decode($encoded);

        $redeliveryStamps = $decoded->all(RedeliveryStamp::class);
        self::assertCount(1, $redeliveryStamps);
        self::assertSame(3, $redeliveryStamps[0]->getRetryCount());
        self::assertSame(
            $redeliveredAt->format(DATE_ATOM),
            $redeliveryStamps[0]->getRedeliveredAt()->format(DATE_ATOM),
        );

        $busNameStamps = $decoded->all(BusNameStamp::class);
        self::assertCount(1, $busNameStamps);
        self::assertSame('command.bus', $busNameStamps[0]->getBusName());
    }

    public function testEncodeWritesOneAliasKeyPerStampClass(): void
    {
        $encoded = $this->serializer->encode(new Envelope(new RecordCommand('payload-x'), [
            new RedeliveryStamp(1),
            new TransportNamesStamp(['async']),
            new BusNameStamp('command.bus'),
            new UserContextStamp(7),
        ]));

        $stampKeys = array_values(array_filter(
            array_keys($encoded['headers']),
            static fn (string $key): bool => str_starts_with($key, 'X-Message-Stamp-'),
        ));

        self::assertSame([
            'X-Message-Stamp-redelivery',
            'X-Message-Stamp-transport-names',
            'X-Message-Stamp-bus-name',
            'X-Message-Stamp-user-context',
        ], $stampKeys);
    }

    public function testDecodeReadsStampsFromTheAliasKeyAlone(): void
    {
        $decoded = $this->serializer->decode([
            'headers' => [
                'type' => RecordCommand::class,
                'X-Message-Stamp-redelivery' => '[{"retryCount":2,"redeliveredAt":"2026-01-15T10:30:00+00:00"}]',
                'X-Message-Stamp-bus-name' => '[{"busName":"command.bus"}]',
                'X-Message-Stamp-transport-names' => '[{"transportNames":["async"]}]',
                'X-Message-Stamp-user-context' => '[{"userId":42}]',
            ],
            'body' => '{"value":"payload-x"}',
        ]);

        self::assertSame(2, $decoded->last(RedeliveryStamp::class)?->getRetryCount());
        self::assertSame('command.bus', $decoded->last(BusNameStamp::class)?->getBusName());
        self::assertSame(['async'], $decoded->last(TransportNamesStamp::class)?->getTransportNames());
        self::assertSame(42, $decoded->last(UserContextStamp::class)?->getUserId());
    }

    public function testDecodeIgnoresAFqcnStampKey(): void
    {
        $decoded = $this->serializer->decode([
            'headers' => [
                'type' => RecordCommand::class,
                'X-Message-Stamp-' . RedeliveryStamp::class => '[{"retryCount":3,"redeliveredAt":"2026-01-15T10:30:00+00:00"}]',
                'X-Message-Stamp-' . BusNameStamp::class => '[{"busName":"legacy.bus"}]',
            ],
            'body' => '{"value":"payload-x"}',
        ]);

        self::assertSame('payload-x', $decoded->getMessage()->value);
        self::assertCount(0, $decoded->all(RedeliveryStamp::class));
        self::assertCount(0, $decoded->all(BusNameStamp::class));
    }

    public function testDecodeReadsTheAliasKeyNextToAFqcnKey(): void
    {
        $decoded = $this->serializer->decode([
            'headers' => [
                'type' => RecordCommand::class,
                'X-Message-Stamp-bus-name' => '[{"busName":"alias.bus"}]',
                'X-Message-Stamp-' . BusNameStamp::class => '[{"busName":"legacy.bus"}]',
            ],
            'body' => '{"value":"payload-x"}',
        ]);

        $busNameStamps = $decoded->all(BusNameStamp::class);

        self::assertCount(1, $busNameStamps);
        self::assertSame('alias.bus', $busNameStamps[0]->getBusName());
    }

    public function testDecodeIgnoresAnUnknownStampKey(): void
    {
        $decoded = $this->serializer->decode([
            'headers' => [
                'type' => RecordCommand::class,
                'X-Message-Stamp-sent' => '[{"senderClass":"x"}]',
                'X-Message-Stamp-' . DelayStamp::class => '[{"delay":5000}]',
            ],
            'body' => '{"value":"payload-x"}',
        ]);

        self::assertCount(0, $decoded->all(DelayStamp::class));
        self::assertCount(0, $decoded->all(SentStamp::class));
    }

    public function testEncodeDiscardsNonWhitelistedStampsSilently(): void
    {
        $envelope = new Envelope(new RecordCommand('payload-x'), [
            new SentStamp('Some\Sender'),
        ]);

        $encoded = $this->serializer->encode($envelope);

        self::assertSame(['type' => RecordCommand::class], $encoded['headers']);

        $decoded = $this->serializer->decode($encoded);

        self::assertCount(0, $decoded->all(SentStamp::class));
    }

    public function testEncodeDecodeRoundTripWithoutStampsStaysUnaffected(): void
    {
        $encoded = $this->serializer->encode(new Envelope(new RecordCommand('payload-x')));

        self::assertSame(['type' => RecordCommand::class], $encoded['headers']);

        $decoded = $this->serializer->decode($encoded);

        self::assertInstanceOf(RecordCommand::class, $decoded->getMessage());
        self::assertSame([], $decoded->all()[RedeliveryStamp::class] ?? []);
    }

    public function testEncodeDecodeRoundTripPreservesMultipleStampsOfSameClass(): void
    {
        $envelope = new Envelope(new RecordCommand('payload-x'), [
            new TransportNamesStamp('async'),
            new TransportNamesStamp(['async', 'failed']),
        ]);

        $encoded = $this->serializer->encode($envelope);
        $decoded = $this->serializer->decode($encoded);

        $transportNamesStamps = $decoded->all(TransportNamesStamp::class);
        self::assertCount(2, $transportNamesStamps);
        self::assertSame(['async'], $transportNamesStamps[0]->getTransportNames());
        self::assertSame(['async', 'failed'], $transportNamesStamps[1]->getTransportNames());
    }

    public function testEncodeDecodeRoundTripPreservesUserContextStamp(): void
    {
        $encoded = $this->serializer->encode(new Envelope(new RecordCommand('payload-x'), [
            new UserContextStamp(42),
        ]));

        self::assertArrayHasKey('X-Message-Stamp-user-context', $encoded['headers']);

        $stamp = $this->serializer->decode($encoded)->last(UserContextStamp::class);

        self::assertInstanceOf(UserContextStamp::class, $stamp);
        self::assertSame(42, $stamp->getUserId());
    }

    public function testUserContextIdKeepsItsTypeForIntAndUuid(): void
    {
        $uuid = '0190d5b4-7a33-7c2e-9f3e-5b7d2c1a8e44';

        foreach ([42, $uuid, '42'] as $id) {
            $encoded = $this->serializer->encode(new Envelope(new RecordCommand('x'), [new UserContextStamp($id)]));

            self::assertSame(json_encode([['userId' => $id]]), $encoded['headers']['X-Message-Stamp-user-context']);
            self::assertSame($id, $this->serializer->decode($encoded)->last(UserContextStamp::class)?->getUserId());
        }
    }

    public function testUserContextIdOfAnotherTypeIsRejected(): void
    {
        $encoded = $this->serializer->encode(new Envelope(new RecordCommand('x'), [new UserContextStamp(1)]));

        foreach (['""', '[1]', '1.5', 'true'] as $json) {
            $encoded['headers']['X-Message-Stamp-user-context'] = '[{"userId":' . $json . '}]';

            try {
                $this->serializer->decode($encoded);
                self::fail('The user id ' . $json . ' must be rejected.');
            } catch (MessageDecodingFailedException $e) {
                self::assertInstanceOf(MiddagInfrastructureException::class, $e->getPrevious());
            }
        }
    }
}
