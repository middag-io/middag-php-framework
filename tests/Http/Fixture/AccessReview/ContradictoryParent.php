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
 * Declares a protection and an opt-out on the same class.
 *
 * @internal
 */
#[Auth(capabilities: ['x'])]
#[Auth(login: false)]
class ContradictoryParent
{
    public function act(): void {}
}
