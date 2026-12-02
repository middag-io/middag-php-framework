<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Auth;

/**
 * The scope of the #[Auth] declaration that brought a capability requirement.
 *
 * The kernel sets it on each requirement when it joins the declarations on an
 * action's path. Each field is null when the declaration did not set it: the
 * attribute's defaults are not a declared scope. Adapters read a requirement's
 * own options first, then its definition's options, then this scope, then
 * their own default.
 *
 * @api
 */
final readonly class DeclarationScope
{
    public function __construct(
        public ?string $context = null,
        public ?int $instanceId = null,
    ) {}
}
