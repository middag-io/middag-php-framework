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

use Symfony\Component\DependencyInjection\Attribute\WhenNot;

/**
 * A service everywhere but production.
 *
 * @internal
 */
#[WhenNot('prod')]
final class NotInProductionService {}
