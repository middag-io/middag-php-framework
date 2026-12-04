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
 * Where the access of an action comes from.
 *
 * - `Declared`: at least one protecting `#[Auth]` on the path of the action;
 * - `OptOut`: a valid `#[Auth(login: false)]` in the body of the concrete class,
 *   or on the closure itself;
 * - `Undeclared`: neither, so {@see AccessDefault} decides.
 *
 * @api
 */
enum AccessSource
{
    case Declared;

    case OptOut;

    case Undeclared;
}
