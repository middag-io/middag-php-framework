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
 * Where a stored message is in its life.
 *
 * @api
 */
enum StoredMessageState: string
{
    /** It failed, and stays until somebody repeats or removes it. */
    case Failed = 'failed';

    /** It failed, and a worker is repeating it now. */
    case Retrying = 'retrying';

    /** It is in the queue, and will still run. */
    case Queued = 'queued';

    /** It ran, and the store still has its copy, as the history of a host queue. */
    case Done = 'done';
}
