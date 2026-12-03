<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\DiscoveryRules\src;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * One of two gateways; #[AsAlias] picks it for the interface.
 *
 * @internal
 */
#[AsAlias(public: true)]
#[AsAlias(id: 'gateway.sandbox', public: true, when: 'dev')]
final class StripeGatewayService implements PaymentGatewayInterface {}
