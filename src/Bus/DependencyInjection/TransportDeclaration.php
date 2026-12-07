<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\DependencyInjection;

/**
 * One transport of a composition, as {@see MessengerTopology::fromContainer()}
 * reads it at compile time.
 *
 * @api
 */
final readonly class TransportDeclaration
{
    /**
     * @param array<string, mixed> $options the transport options given to the factory
     */
    public function __construct(
        public string $name,
        public string $dsn,
        public array $options,
        public string $serializer,
        public ?string $failureTransport,
        public bool $synchronous,
    ) {}
}
