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
 * One bus of {@see MessengerOptions}: the two arguments of FrameworkBundle's
 * `default_middleware` that the framework keeps.
 *
 * A bus has no middleware hook: an adapter inserts a middleware into the
 * `<bus>.middleware` parameter (see {@see MessengerConfigurator}).
 *
 * @api
 */
final readonly class BusOptions
{
    public function __construct(
        public bool $allowNoSenders = true,
        public bool $allowNoHandlers = false,
    ) {}
}
