<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture;

use Attribute;

/**
 * Stand-in for a host adapter's platform attribute (a CSRF opt-out, say),
 * read by a test kernel's applyPlatformAuth().
 *
 * @internal
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class PlatformCheckOptOut {}
