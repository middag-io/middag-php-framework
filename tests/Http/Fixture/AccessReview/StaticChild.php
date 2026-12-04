<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture\AccessReview;

use Middag\Framework\Http\Attribute\Auth;

/**
 * Inherits the static actions of its parent and carries its own protection.
 *
 * @internal
 */
#[Auth(capabilities: ['admin.only'])]
final class StaticChild extends StaticBase {}
