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

use Closure;
use DateTimeImmutable;
use Symfony\Component\Messenger\Envelope;

/**
 * One message as a store keeps it.
 *
 * @api
 */
final readonly class StoredMessage
{
    /**
     * @param string            $id       the id of the message, which no other one of the store has, and with which the reading goes on
     * @param null|Envelope     $envelope null when the message cannot be opened
     * @param DateTimeImmutable $since    when the store received it: for one that failed, the time of the failure
     * @param Closure(): ?bool  $remove   removes it: true when it did, false when a worker has it, and null when it was no longer there
     */
    public function __construct(
        public string $id,
        public ?Envelope $envelope,
        public DateTimeImmutable $since,
        public StoredMessageState $state,
        private Closure $remove,
    ) {}

    /**
     * @return null|bool true when it is gone by this call, false when a worker has it, and null when it was no longer there
     */
    public function remove(): ?bool
    {
        return ($this->remove)();
    }
}
