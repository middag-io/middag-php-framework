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
 * Fires after the update; not cancellable (Laravel's `updated` event).
 *
 * @api
 */
final class Updated extends ModelEvent {}
