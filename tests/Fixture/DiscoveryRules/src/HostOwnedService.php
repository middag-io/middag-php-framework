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

/**
 * The only implementation of HostOwnedInterface; a host alias for the
 * interface must survive discovery.
 *
 * @internal
 */
final class HostOwnedService implements HostOwnedInterface {}
