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
 * A durable factory that claims an empty scheme, which would match every DSN.
 *
 * @implements DurableFailureTransportFactoryInterface<ArrayFailureTransport>
 *
 * @internal
 */
final readonly class SchemelessFailureTransportFactory implements DurableFailureTransportFactoryInterface
{
    public static function durableScheme(): string
    {
        return '';
    }

    public function createTransport(#[SensitiveParameter] string $dsn, #[SensitiveParameter] array $options, SerializerInterface $serializer): TransportInterface
    {
        return new ArrayFailureTransport(new ArrayFailureStore());
    }

    public function supports(#[SensitiveParameter] string $dsn, #[SensitiveParameter] array $options): bool
    {
        return true;
    }
}
