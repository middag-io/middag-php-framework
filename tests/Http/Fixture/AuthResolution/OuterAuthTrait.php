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
 * Outer trait with its own #[Auth] that also uses the inner trait.
 *
 * @internal
 */
#[Auth(login: true, capabilities: ['outer:cap'])]
trait OuterAuthTrait
{
    use InnerAuthTrait;
}
