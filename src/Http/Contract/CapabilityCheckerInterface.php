<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Contract;

use Middag\Framework\Http\Auth\CapabilityRequirement;

/**
 * The capability port of the access gate (FW-020).
 *
 * It checks the current user. The adapter resolves the scope with
 * `$requirement->scope($definition)` (FW-018) and denies when it is null. A
 * capability the host does not know is denied, never granted. An exception
 * thrown here is a denial too: the gate never lets it through.
 *
 * @api
 */
interface CapabilityCheckerInterface
{
    public function isGranted(CapabilityRequirement $requirement): bool;
}
