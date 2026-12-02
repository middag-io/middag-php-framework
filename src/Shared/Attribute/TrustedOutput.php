<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Shared\Attribute;

use Attribute;

/**
 * Opts a shortcode handler out of the adapter's output sanitization.
 *
 * By default the adapter sanitizes shortcode output before it reaches the
 * rendered HTML (on WordPress, through `wp_kses_post()`). A handler marked
 * #[TrustedOutput] skips that step, and its author becomes responsible for
 * escaping everything that comes from the content author or the request.
 *
 * With the attribute, the handler escapes what it receives:
 *
 *     #[TrustedOutput]
 *     final class MyShortcodeHandler
 *     {
 *         public function __invoke(array $attrs): string
 *         {
 *             return '<div class="custom">' . htmlspecialchars((string) ($attrs['content'] ?? ''), ENT_QUOTES) . '</div>';
 *         }
 *     }
 *
 * Without the attribute, the same handler can return the value as is: the
 * adapter sanitizes the output.
 *
 * @api
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD)]
final readonly class TrustedOutput {}
