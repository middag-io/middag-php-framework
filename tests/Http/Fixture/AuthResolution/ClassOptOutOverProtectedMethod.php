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
 * Opts out at class level while the action it executes (the parent's) is protected.
 *
 * @internal
 */
#[Auth(login: false)]
final class ClassOptOutOverProtectedMethod extends MethodGuardedParent {}
