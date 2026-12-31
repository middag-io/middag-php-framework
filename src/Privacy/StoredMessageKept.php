<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Privacy;

/**
 * Why {@see StoredMessagesPlace} keeps a message after an erasure.
 *
 * An open enum: a MINOR may add a reason. Code that turns it into a text keeps
 * an answer for a reason it does not know.
 *
 * @api
 */
enum StoredMessageKept: string
{
    /** The person only sent it, or acted when it was sent. The data in it is not known to be theirs. */
    case OnlySent = 'only_sent';

    /** It is in the queue, and will still run. When it fails, a new request erases it. */
    case Queued = 'queued';

    /** A worker is repeating it now. When that works it is gone by itself, and when it fails a new request erases it. */
    case Retrying = 'retrying';
}
