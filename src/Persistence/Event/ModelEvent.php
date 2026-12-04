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

use Middag\Framework\Persistence\Model;

/**
 * Base of every Model event (FW-013). The event name is the event class, as
 * the framework dispatcher uses it; the names follow Laravel's
 * `Illuminate\Database\Eloquent\Concerns\HasEvents::getObservableEvents()`.
 *
 * @api
 */
abstract class ModelEvent
{
    public function __construct(public readonly Model $model) {}
}
