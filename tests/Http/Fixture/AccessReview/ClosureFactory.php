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

use Closure;
use Middag\Framework\Http\Attribute\Auth;

/**
 * Hands out an anonymous closure created inside a protected class.
 *
 * @internal
 */
#[Auth(capabilities: ['class.cap'])]
final class ClosureFactory
{
    public function anonymous(): Closure
    {
        return static fn (): null => null;
    }
}
