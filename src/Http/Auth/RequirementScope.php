<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Auth;

/**
 * The scope a capability requirement is checked in: a context level name and
 * an instance id, resolved as one pair by {@see CapabilityRequirement::scope()}.
 *
 * Whether the level exists on the host is the adapter's check.
 *
 * @api
 */
final readonly class RequirementScope
{
    public function __construct(
        public string $context,
        public int $instanceId,
    ) {}
}
