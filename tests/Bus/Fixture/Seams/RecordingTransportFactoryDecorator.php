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

use Closure;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * A decorator of `messenger.transport_factory`, as a consumer registers it:
 * it records every transport creation and hands it to the chain it wraps.
 * When `$rewrite` is set it may change the DSN and add options first, the way
 * a decorator picks a broker at run time.
 *
 * @implements TransportFactoryInterface<TransportInterface>
 *
 * @internal
 */
final class RecordingTransportFactoryDecorator implements TransportFactoryInterface
{
    /** @var list<array{dsn: string, options: array<mixed>, class: class-string}> */
    public static array $seen = [];

    /** @var null|Closure(string, array<mixed>): array{string, array<mixed>} */
    public static ?Closure $rewrite = null;

    /**
     * @param TransportFactoryInterface<TransportInterface> $inner
     */
    public function __construct(
        private readonly TransportFactoryInterface $inner,
    ) {}

    public static function reset(): void
    {
        self::$seen = [];
        self::$rewrite = null;
    }

    public function createTransport(string $dsn, array $options, SerializerInterface $serializer): TransportInterface
    {
        if (self::$rewrite instanceof Closure) {
            [$dsn, $options] = (self::$rewrite)($dsn, $options);
        }

        $transport = $this->inner->createTransport($dsn, $options, $serializer);
        self::$seen[] = ['dsn' => $dsn, 'options' => $options, 'class' => $transport::class];

        return $transport;
    }

    public function supports(string $dsn, array $options): bool
    {
        return $this->inner->supports($dsn, $options);
    }
}
