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
 * attribute's defaults are not a declared scope. Adapters do not read it
 * directly: {@see CapabilityRequirement::scope()} resolves the scope to check,
 * with `system`/0 as the fixed lowest source, and an adapter denies the
 * requirement when that returns null.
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
