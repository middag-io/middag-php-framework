<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases;

/** What a case that does not pass is. A case with none of these passes. */
enum Outcome: string
{
    case Fails = 'fails';

    case Missing = 'does not exist';

    case NotHere = 'does not apply here';
}
