<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Context;

use InvalidArgumentException;
use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * The instant at which a message was dispatched for the first time, in seconds
 * of the Unix epoch.
 *
 * The total time of a piece of work is counted from it, so a transport keeps
 * it across every redelivery and every retry, and never writes it again. A
 * message that arrives with none, such as one of the scheduler, which nobody
 * sends, gets one at its first reading. For a message that was sent with a delay, it
 * is the instant at which that delay ends.
 *
 * With more than one in an envelope, the last counts. So a listener that sends
 * a message back only to wait, for a reason that is not a failure, adds a
 * stamp that is later by that wait, and the wait does not use up the total
 * time.
 *
 * @api
 */
final readonly class FirstDispatchStamp implements StampInterface
{
    public function __construct(private int $at)
    {
        if ($at < 0) {
            throw new InvalidArgumentException('The instant of a first dispatch is not before the Unix epoch.');
        }
    }

    /**
     * Seconds of the Unix epoch.
     */
    public function at(): int
    {
        return $this->at;
    }
}
