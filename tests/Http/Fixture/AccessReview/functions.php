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

use Middag\Framework\Http\Attribute\Middleware;
use Symfony\Component\HttpFoundation\Response;

/**
 * A named function that declares #[Middleware].
 *
 * @internal
 */
#[Middleware('named.function.middleware')]
function middlewareDeclaringFunction(): Response
{
    return new Response('function body');
}

/**
 * A named function that declares nothing.
 *
 * @internal
 */
function plainFunction(): Response
{
    return new Response('plain function');
}
