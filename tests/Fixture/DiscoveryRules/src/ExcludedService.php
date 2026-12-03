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

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Never a service: #[Exclude].
 *
 * @internal
 */
#[Exclude]
final class ExcludedService implements HostOwnedInterface {}
