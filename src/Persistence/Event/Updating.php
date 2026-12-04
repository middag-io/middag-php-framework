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
 * Fires before the write; cancel() stops it (Laravel's `updating` event).
 *
 * @api
 */
final class Updating extends CancellableModelEvent {}
