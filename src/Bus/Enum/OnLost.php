<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Enum;

/**
 * What happens to a piece of work whose delivery was lost: the worker stopped,
 * or nobody knows whether the work ran.
 *
 * @api
 */
enum OnLost: string
{
    /** The work runs again. It is the choice for work that is safe to repeat. */
    case Repeat = 'repeat';

    /** The work waits for a person, who decides. It is the choice for work that must not run twice. */
    case Hold = 'hold';
}
