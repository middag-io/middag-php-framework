<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\CapabilityApp\Module\Checker;

use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;

/**
 * A checker of the application, which decides by itself.
 *
 * @internal
 */
final class OwnChecker implements CapabilityCheckerInterface
{
    public function isGranted(CapabilityRequirement $requirement): bool
    {
        return 'reports.view' === $requirement->key();
    }
}
