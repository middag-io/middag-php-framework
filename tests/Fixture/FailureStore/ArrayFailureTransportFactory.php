<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\FailureStore;

use Middag\Framework\Bus\Transport\DurableFailureTransportFactoryInterface;
use SensitiveParameter;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The factory of {@see ArrayFailureTransport}, for the DSN `array-failed://`.
 *
 * @implements DurableFailureTransportFactoryInterface<ArrayFailureTransport>
 *
 * @internal
 */
final readonly class ArrayFailureTransportFactory implements DurableFailureTransportFactoryInterface
{
    public const string SCHEME = 'array-failed://';

    public function __construct(private ArrayFailureStore $store = new ArrayFailureStore()) {}

    public static function durableScheme(): string
    {
        return self::SCHEME;
    }

    public function createTransport(#[SensitiveParameter] string $dsn, #[SensitiveParameter] array $options, SerializerInterface $serializer): TransportInterface
    {
        return new ArrayFailureTransport($this->store);
    }

    public function supports(#[SensitiveParameter] string $dsn, #[SensitiveParameter] array $options): bool
    {
        return str_starts_with($dsn, self::SCHEME);
    }
}
