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

/**
 * Does not override the opted-out action: the executed method is the parent's,
 * so its opt-out applies.
 *
 * @internal
 */
final class MethodOptOutInheritingChild extends MethodOptOutParent {}
