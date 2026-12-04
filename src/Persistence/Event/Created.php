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
 * Fires after the insert; not cancellable (Laravel's `created` event).
 *
 * @api
 */
final class Created extends ModelEvent {}
