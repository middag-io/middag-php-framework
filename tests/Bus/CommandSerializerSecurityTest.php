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

use ArrayObject;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Contract\CommandInterface;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Serializer\Fixture\AbstractCommandType;
use Middag\Framework\Tests\Bus\Serializer\Fixture\GadgetMessage;
use Middag\Framework\Tests\Bus\Serializer\Fixture\GadgetStamp;
use Middag\Framework\Tests\Bus\Serializer\Fixture\SerializerProbe;
use Middag\Framework\Tests\Bus\Serializer\Fixture\UndecodableRowDouble;
use Middag\Framework\Tests\Bus\Serializer\Fixture\UnserializeProbe;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SplFileObject;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentStamp;

/**
 * Security default 10 (FW-008, Serialized-payload contract): a queue row is
 * data an attacker may reach, so it can neither choose a class outside the
 * payload contract nor carry a stamp outside the closed list, and nothing is
 * `unserialize()`d.
 *
 * @internal
 */
#[CoversClass(CommandSerializer::class)]
final class CommandSerializerSecurityTest extends TestCase
{
    private CommandSerializer $serializer;

    protected function setUp(): void
    {
        $this->serializer = new CommandSerializer();
        SerializerProbe::reset();
    }

    protected function tearDown(): void
    {
        SerializerProbe::reset();
    }

    /**
     * @param class-string $type
     */
    #[Test]
    #[DataProvider('classesOutsideTheContract')]
    public function aTypeHeaderOutsideTheContractIsRefusedAndNeverInstantiated(string $type): void
    {
        try {
            $this->serializer->decode(['headers' => ['type' => $type], 'body' => '{"value":"x"}']);
            self::fail($type . ' is outside the payload contract and must not decode.');
        } catch (MessageDecodingFailedException) {
            self::assertSame([], SerializerProbe::$events, 'the class was instantiated or called');
        }
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function classesOutsideTheContract(): iterable
    {
        yield 'a gadget with its own fromPayload' => [GadgetMessage::class];

        yield 'stdClass' => [stdClass::class];

        yield 'ArrayObject' => [ArrayObject::class];

        yield 'a class with a side-effect constructor' => [SplFileObject::class];

        yield 'an interface of the contract itself' => [CommandInterface::class];

        yield 'an abstract subtype of the contract' => [AbstractCommandType::class];
    }

    #[Test]
    public function aMessageOutsideTheContractIsRefusedOnEncode(): void
    {
        foreach ([new stdClass(), new GadgetMessage(), new ArrayObject()] as $message) {
            try {
                $this->serializer->encode(new Envelope($message));
                self::fail($message::class . ' must not encode.');
            } catch (MiddagInfrastructureException $e) {
                self::assertStringContainsString('only encodes', $e->getMessage());
            }
        }
    }

    #[Test]
    #[DataProvider('malformedClassNames')]
    public function aTypeHeaderThatIsNotAClassNameNeverReachesTheAutoloader(string $type): void
    {
        // Warm the decode path first: the first refusal of a process loads the
        // exception classes, which the probe would otherwise record. The
        // assertion is about names taken from the row, in any test order.
        try {
            $this->serializer->decode(['headers' => ['type' => 'not a class'], 'body' => '{}']);
        } catch (MessageDecodingFailedException) {
        }

        $seen = [];
        $probe = static function (string $class) use (&$seen): void {
            $seen[] = $class;
        };

        spl_autoload_register($probe, true, true);

        try {
            $this->serializer->decode(['headers' => ['type' => $type], 'body' => '{}']);
            self::fail('A malformed type must not decode.');
        } catch (MessageDecodingFailedException) {
            // expected
        } finally {
            spl_autoload_unregister($probe);
        }

        self::assertSame([], $seen, 'the autoloader was asked to load a name taken from the row');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedClassNames(): iterable
    {
        yield 'path traversal' => ['Middag\..\..\..\etc\passwd'];

        yield 'slashes' => ['../../vendor/autoload'];

        yield 'forward slash namespace' => ['Middag/Framework/Tests/Bus/Fixture/RecordCommand'];

        yield 'leading separator' => ['\\' . RecordCommand::class];

        yield 'double separator' => ['Middag\\\Framework\\\Bus'];

        yield 'nul byte' => ["Middag\0Framework"];

        yield 'whitespace' => ['Middag Framework'];

        yield 'dot' => ['Middag.Framework'];

        yield 'empty' => [''];
    }

    #[Test]
    public function aTypeHeaderThatIsNotAStringIsRefused(): void
    {
        $refused = 0;

        foreach ([['type' => [RecordCommand::class]], ['type' => 7], ['type' => null], []] as $headers) {
            try {
                $this->serializer->decode(['headers' => $headers, 'body' => '{}']);
                self::fail('A non-string type must not decode.');
            } catch (MessageDecodingFailedException) {
                ++$refused;
            }
        }

        self::assertSame(4, $refused);

        $this->expectException(MessageDecodingFailedException::class);
        $this->serializer->decode(['headers' => 'not a map', 'body' => '{}']);
    }

    #[Test]
    public function aStampOutsideTheListIsNotWrittenAndNotInstantiated(): void
    {
        $encoded = $this->serializer->encode(new Envelope(new RecordCommand('x'), [
            new GadgetStamp('payload'),
            new SentStamp('Some\Sender'),
        ]));

        self::assertSame(['type' => RecordCommand::class], $encoded['headers']);

        $decoded = $this->serializer->decode($encoded);

        self::assertCount(0, $decoded->all(GadgetStamp::class));
        self::assertCount(0, $decoded->all(SentStamp::class));
    }

    #[Test]
    public function aStampHeaderNamingAClassIsNeverInstantiated(): void
    {
        $decoded = $this->serializer->decode([
            'headers' => [
                'type' => RecordCommand::class,
                'X-Message-Stamp-' . GadgetStamp::class => '[{"note":"boom"}]',
                'X-Message-Stamp-gadget' => '[{"note":"boom"}]',
                'X-Message-Stamp-' . SentStamp::class => '[{"senderClass":"x"}]',
            ],
            'body' => '{"value":"x"}',
        ]);

        self::assertSame([], SerializerProbe::$events, 'a stamp class named by a header was instantiated');
        self::assertCount(0, $decoded->all(GadgetStamp::class));
        self::assertCount(0, $decoded->all(SentStamp::class));
        self::assertSame([], $decoded->all()[RedeliveryStamp::class] ?? []);
    }

    #[Test]
    public function aPhpSerializedBodyOrStampIsNeverUnserialized(): void
    {
        $object = serialize(new UnserializeProbe());
        SerializerProbe::reset();

        // The probe is live: a real unserialize() of the row would record it.
        unserialize($object);
        self::assertSame(['unserialize:' . UnserializeProbe::class], SerializerProbe::$events);
        SerializerProbe::reset();

        foreach ([
            ['headers' => ['type' => RecordCommand::class], 'body' => $object],
            ['headers' => ['type' => RecordCommand::class, 'X-Message-Stamp-redelivery' => $object], 'body' => '{"value":"x"}'],
            ['headers' => ['type' => RecordCommand::class], 'body' => '{"value":' . json_encode($object) . '}'],
        ] as $row) {
            try {
                $this->serializer->decode($row);
            } catch (MessageDecodingFailedException) {
                // refused or decoded as plain data: either way nothing was unserialized
            }
        }

        self::assertSame([], SerializerProbe::$events, 'a PHP-serialized value was turned into an object');
    }

    #[Test]
    public function theSerializerSourceNeverCallsUnserialize(): void
    {
        $source = (string) file_get_contents((string) (new ReflectionClass(CommandSerializer::class))->getFileName());
        $code = implode('', array_map(
            static fn (array|string $token): string => is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : (is_array($token) ? $token[1] : $token),
            token_get_all($source),
        ));

        self::assertDoesNotMatchRegularExpression('/\bunserialize\s*\(/', $code);
        self::assertDoesNotMatchRegularExpression('/\bnew\s+\$/', $code, 'a class named by data is never instantiated');
    }

    #[Test]
    public function aJsonBombIsAnUndecodableRowNotACrash(): void
    {
        $this->expectException(MessageDecodingFailedException::class);

        $this->serializer->decode([
            'headers' => ['type' => RecordCommand::class],
            'body' => str_repeat('[', 5000) . str_repeat(']', 5000),
        ]);
    }

    #[Test]
    public function aFailureEnvelopeIsReEmittedWithoutDecodingOrInstantiatingTheRow(): void
    {
        $body = serialize(new GadgetMessage());
        SerializerProbe::reset();

        $row = [
            'body' => $body,
            'headers' => [
                'type' => GadgetMessage::class,
                'Content-Type' => 'application/json',
                'X-Message-Stamp-' . GadgetStamp::class => '[{}]',
                'broken' => ['not', 'a', 'string'],
            ],
        ];

        $encoded = $this->serializer->encode(new Envelope($this->decodingFailure($row), [new RedeliveryStamp(2)]));

        self::assertSame($body, $encoded['body'], 'the body is copied as a string');
        self::assertSame(GadgetMessage::class, $encoded['headers']['type'], 'the original type header is re-emitted');
        self::assertSame('application/json', $encoded['headers']['Content-Type']);
        self::assertArrayNotHasKey('broken', $encoded['headers'], 'a header that is not a string is dropped');
        self::assertArrayHasKey('X-Message-Stamp-redelivery', $encoded['headers'], 'the list stamps of the envelope are written');
        self::assertSame([], SerializerProbe::$events, 'the row was decoded or instantiated');

        // What was re-emitted is still not decodable: the gadget class stays outside the contract.
        try {
            $this->serializer->decode($encoded);
            self::fail('The re-emitted row must stay undecodable.');
        } catch (MessageDecodingFailedException) {
            self::assertSame([], SerializerProbe::$events);
        }
    }

    #[Test]
    public function aFailureEnvelopeWithoutAStringBodyIsStillSentToTheFailureTransport(): void
    {
        $encoded = $this->serializer->encode(new Envelope($this->decodingFailure(['body' => ['x'], 'headers' => 'x'])));

        self::assertSame('', $encoded['body']);
        self::assertSame([], $encoded['headers']);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function decodingFailure(array $row): MessageDecodingFailedException
    {
        if (property_exists(MessageDecodingFailedException::class, 'encodedEnvelope')) {
            // The fourth argument only exists on 8.1.
            return (new ReflectionClass(MessageDecodingFailedException::class))->newInstanceArgs(['undecodable', 0, null, $row]);
        }

        return new UndecodableRowDouble('undecodable', $row);
    }
}
