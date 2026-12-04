<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Session;

/**
 * Where the framework runs, as far as the session is concerned.
 *
 * `Standalone` owns the PHP session: the native storage, the save step and the
 * session id. `Host` runs inside a session that the host opened and closes (a
 * Moodle or WordPress plugin): the host supplies a {@see HostSessionStorage}.
 *
 * @api
 */
enum SessionTarget: string
{
    case Standalone = 'standalone';

    case Host = 'host';
}
