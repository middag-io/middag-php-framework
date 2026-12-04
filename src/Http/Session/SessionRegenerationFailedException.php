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

use Middag\Framework\Exception\MiddagInfrastructureException;

/**
 * The storage could not give the session a new id (`regenerate()`, `migrate()`
 * or `invalidate()` returned false, as the native storage does once headers
 * are sent).
 *
 * A login or logout that goes on after this keeps the old id alive, which is
 * session fixation, so the caller aborts instead of reporting success.
 *
 * @api
 */
final class SessionRegenerationFailedException extends MiddagInfrastructureException {}
