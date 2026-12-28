<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Persistence\Event;

/**
 * Fires after a delete that removed the row; not cancellable (Laravel's
 * `deleted` event, which also fires when the row was already gone).
 *
 * @api
 */
final class Deleted extends ModelEvent {}
