<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Security;

/**
 * The access of a route that declares no `#[Auth]` (FW-020, Access default).
 *
 * It must agree with the authenticator: `RequireLogin` with one bound,
 * `Public` without one. Any other pair fails the boot.
 *
 * @api
 */
enum AccessDefault
{
    case RequireLogin;

    case Public;

    public static function forAuthenticator(bool $authenticatorBound): self
    {
        return $authenticatorBound ? self::RequireLogin : self::Public;
    }
}
