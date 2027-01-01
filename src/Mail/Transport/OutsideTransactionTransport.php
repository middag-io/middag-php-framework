<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Mail\Transport;

use Closure;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Database\OutsideInTransactionException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Refuses an e-mail while a transaction of the library is open. It is around
 * every mail transport that the container binds, the one of a host too.
 *
 * @internal
 */
final readonly class OutsideTransactionTransport implements TransportInterface
{
    /**
     * @param Closure(): AfterCommitQueue $transactions built at the first e-mail, because it may need the database
     */
    public function __construct(private TransportInterface $transport, private Closure $transactions) {}

    public function __toString(): string
    {
        return (string) $this->transport;
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $transactions = ($this->transactions)();

        if ($transactions->isInside()) {
            throw new OutsideInTransactionException('An e-mail', $transactions->isOpen());
        }

        return $this->transport->send($message, $envelope);
    }
}
