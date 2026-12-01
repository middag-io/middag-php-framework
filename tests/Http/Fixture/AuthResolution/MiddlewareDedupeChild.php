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

use Middag\Framework\Http\Attribute\Middleware;

/**
 * Repeats the parent's class middleware and adds one.
 *
 * @internal
 */
#[Middleware('parent.class', 'child.extra')]
final class MiddlewareDedupeChild extends MiddlewareParent {}
