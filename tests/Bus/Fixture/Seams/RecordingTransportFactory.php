<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture\Seams;

use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * A transport factory of the chain that serves one DSN scheme and records what
 * it was given.
 *
 * @implements TransportFactoryInterface<InMemoryTransport>
 *
 * @internal
 */
final class RecordingTransportFactory implements TransportFactoryInterface
{
    /** @var list<array{factory: string, dsn: string, options: array<mixed>}> */
    public static array $created = [];

    public function __construct(
        private readonly string $scheme,
    ) {}

    public static function reset(): void
    {
        self::$created = [];
    }

    public function createTransport(string $dsn, array $options, SerializerInterface $serializer): TransportInterface
    {
        self::$created[] = ['factory' => $this->scheme, 'dsn' => $dsn, 'options' => $options];

        return new InMemoryTransport();
    }

    public function supports(string $dsn, array $options): bool
    {
        return str_starts_with($dsn, $this->scheme . '://');
    }
}
