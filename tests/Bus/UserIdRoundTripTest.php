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

use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;

/**
 * A command with an integer id and one with a UUID cross a transport (encode,
 * then decode, as the persistent transports do) with the same type and value.
 *
 * @internal
 */
#[CoversClass(CommandSerializer::class)]
#[CoversClass(UserContextStamp::class)]
final class UserIdRoundTripTest extends TestCase
{
    #[Test]
    public function anIntegerIdAndAUuidCrossATransportWithTheSameTypeAndValue(): void
    {
        $uuid = '0190d5b4-7a33-7c2e-9f3e-5b7d2c1a8e44';

        foreach ([42, $uuid, '42', null] as $id) {
            $serializer = new CommandSerializer();
            $decoded = $serializer->decode($serializer->encode(
                (new Envelope(new RecordCommand('x')))->with(new UserContextStamp($id)),
            ));

            $stamp = $decoded->last(UserContextStamp::class);

            $this->assertInstanceOf(UserContextStamp::class, $stamp);
            $this->assertSame($id, $stamp->getUserId());
        }
    }

    #[Test]
    public function anEmptyStringAnArrayAndAFloatAreRejected(): void
    {
        $serializer = new CommandSerializer();
        $encoded = $serializer->encode((new Envelope(new RecordCommand('x')))->with(new UserContextStamp(1)));

        foreach (['', [1], 1.5] as $bad) {
            $tampered = $encoded;
            $tampered['headers'] = $this->withUserId($encoded['headers'], $bad);

            try {
                $serializer->decode($tampered);
                $this->fail('A user id of type ' . get_debug_type($bad) . ' must be rejected.');
            } catch (MessageDecodingFailedException $e) {
                $this->assertInstanceOf(MiddagInfrastructureException::class, $e->getPrevious());
            }
        }
    }

    /**
     * @param array<string, mixed> $headers
     *
     * @return array<string, mixed>
     */
    private function withUserId(array $headers, mixed $id): array
    {
        $headers['X-Message-Stamp-user-context'] = json_encode([['userId' => $id]], JSON_THROW_ON_ERROR);

        return $headers;
    }
}
