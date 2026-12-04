<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Serializer\Fixture;

use Middag\Framework\Bus\Command\CommandSerializer;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Delegates to {@see CommandSerializer} and keeps every row it wrote and every
 * envelope it read, so a test sees what a transport stored and what came back.
 *
 * @internal
 */
final class RecordingSerializer implements SerializerInterface
{
    /** @var list<array<string, mixed>> */
    public array $written = [];

    /** @var list<Envelope> */
    public array $read = [];

    private readonly CommandSerializer $inner;

    public function __construct()
    {
        $this->inner = new CommandSerializer();
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        return $this->read[] = $this->inner->decode($encodedEnvelope);
    }

    public function encode(Envelope $envelope): array
    {
        return $this->written[] = $this->inner->encode($envelope);
    }
}
