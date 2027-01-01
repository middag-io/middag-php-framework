<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging;

/**
 * The way in of the message that a worker handles now: `task` for a work of the
 * queue, `cron` for one that a schedule started, and null outside a message.
 * The worker writes it, and {@see NullOriginResolver} reads it.
 *
 * @internal
 */
final class WorkInHand
{
    /** @var null|'cron'|'task' */
    public ?string $origin = null;
}
