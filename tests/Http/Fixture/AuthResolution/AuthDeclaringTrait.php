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
use Middag\Framework\Http\Attribute\Middleware;

/**
 * Trait that carries a class-level #[Auth] and #[Middleware].
 *
 * @internal
 */
#[Auth(login: true, capabilities: ['trait:cap'])]
#[Middleware('trait.middleware')]
trait AuthDeclaringTrait {}
