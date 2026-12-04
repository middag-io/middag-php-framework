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

use Middag\Framework\Exception\MiddagException;

/**
 * The code asked to change the session id (`regenerate()`, `migrate()`,
 * `invalidate()`) and the host owns that id: it stores it in its own session
 * manager, so a change behind its back would break the session.
 *
 * A developer error, not a runtime failure: it answers 500. It descends from the
 * framework root, as every exception of the package does.
 *
 * @api
 */
final class HostSessionOwnedException extends MiddagException {}
