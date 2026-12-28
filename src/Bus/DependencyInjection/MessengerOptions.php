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

use Middag\Framework\Bus\Attribute\Delivery;

/**
 * The transports, routes and buses of the messenger configuration that
 * {@see MessengerConfigurator::configure()} turns into definitions: the
 * `framework.messenger` config tree of FrameworkBundle as plain code (FW-008).
 *
 * @api
 */
final readonly class MessengerOptions
{
    /**
     * @param array<string, TransportOptions>       $transports       by transport name
     * @param array<'*'|class-string, list<string>> $routing          extra routes for classes that cannot carry `#[AsMessage]`, as FrameworkBundle's `routing`
     * @param array<string, BusOptions>             $buses            by bus service id; empty means one bus, `messenger.bus.default`
     * @param null|string                           $failureTransport name of the failure transport; required as soon as one transport is not synchronous
     * @param null|string                           $defaultBus       the bus that gets the `messenger.default_bus` and `MessageBusInterface` aliases; null picks the only bus
     * @param array<class-string, Delivery>         $delivery         what happens with a lost delivery and the total time, for a type that the application cannot annotate with `#[Delivery]`, or whose answer it changes
     */
    public function __construct(
        public array $transports = [],
        public ?string $failureTransport = null,
        public array $routing = [],
        public array $buses = [],
        public ?string $defaultBus = null,
        public array $delivery = [],
    ) {}
}
