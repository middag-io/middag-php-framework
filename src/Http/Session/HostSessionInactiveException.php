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
 * The host closed its session, or never opened one, and the code asked the
 * storage to start or to hand out a bag. A write at that point would be lost
 * without a sound, so it fails loud instead.
 *
 * A developer error, not a runtime failure: it answers 500. It descends from the
 * framework root, as every exception of the package does.
 *
 * @api
 */
final class HostSessionInactiveException extends MiddagException {}
