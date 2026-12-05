<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime;

/**
 * The explicit choice of a standalone application without an authenticator
 * (FW-025). It has one case, so running without login is always written out.
 *
 * @api
 */
enum NoAuthenticator
{
    case None;
}
