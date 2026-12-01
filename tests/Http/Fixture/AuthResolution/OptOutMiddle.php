<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture\AuthResolution;

use Middag\Framework\Http\Attribute\Auth;

/**
 * Ancestor that opts out at class level under a guarded grandparent.
 *
 * @internal
 */
#[Auth(login: false)]
abstract class OptOutMiddle extends GrandGuarded {}
