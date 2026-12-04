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

use Psr\EventDispatcher\StoppableEventInterface;

/**
 * An `-ing` event: a listener cancels the operation with cancel().
 *
 * PSR-14 gives a listener no useful return value and
 * StoppableEventInterface only stops propagation, so the event carries the
 * state. A cancelled event stops the operation before any SQL and later
 * listeners do not run. Laravel's closure that returns `false` is translated
 * to cancel() by the `Model::creating()` family of helpers, never mapped onto
 * PSR-14 directly (`Illuminate\Database\Eloquent\Concerns\HasEvents::fireModelEvent()`).
 *
 * @api
 */
abstract class CancellableModelEvent extends ModelEvent implements StoppableEventInterface
{
    private bool $cancelled = false;

    public function cancel(): void
    {
        $this->cancelled = true;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled;
    }

    public function isPropagationStopped(): bool
    {
        return $this->cancelled;
    }
}
