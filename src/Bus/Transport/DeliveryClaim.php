<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Transport;

use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

/**
 * One delivery of a `doctrine://` message to one worker: the row, and the time
 * the row was delivered at. When the `redeliver_timeout` passes and another
 * worker takes the row, that time changes, and this delivery finishes nothing.
 *
 * It is a stamp of the received envelope, so it is still there when Symfony sends
 * the retry of a message. It is never written to a queue.
 *
 * @internal
 */
final class DeliveryClaim implements NonSendableStampInterface
{
    /** @var array<string, true> every time that was of this delivery */
    private array $times;

    /**
     * @param string $deliveredAt as the database writes it, so it is compared as it was read
     * @param bool   $redelivered another worker took the row before and did not finish it
     */
    public function __construct(
        public readonly string $table,
        public readonly string $id,
        string $deliveredAt,
        public readonly bool $redelivered,
    ) {
        $this->times = [$deliveredAt => true];
    }

    /**
     * Whether the time in the row is one of this delivery. A keepalive inside a
     * transaction that is undone leaves the row with an earlier one.
     */
    public function has(?string $deliveredAt): bool
    {
        return $deliveredAt !== null && isset($this->times[$deliveredAt]);
    }

    /**
     * A keepalive moved the time of the same delivery.
     */
    public function renew(string $deliveredAt): void
    {
        $this->times[$deliveredAt] = true;
    }
}
