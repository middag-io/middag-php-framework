<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Mail;

use Middag\Framework\Exception\MiddagInfrastructureException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Address;

/**
 * The message did not reach everybody, and this says who, for each recipient:
 *
 * - `$refused`: the server, or the host, said no to them;
 * - `$delivered`: the message was accepted for them, before or in spite of the
 *   others, so do not send it to them again;
 * - `$unknown`: whoever sends does not know. A host that answers only "it failed"
 *   for the whole message puts everybody here.
 *
 * A recipient that is in none of the three received nothing, because of the
 * refusal of another. The message of the exception counts the recipients and
 * never has an address.
 *
 * @api
 */
final class RefusedRecipientsException extends MiddagInfrastructureException implements TransportExceptionInterface
{
    private string $debug = '';

    /**
     * @param list<Address> $refused
     * @param list<Address> $delivered
     * @param list<Address> $unknown
     * @param string        $reason    why, with no address of a person and no subject
     */
    public function __construct(
        public readonly array $refused,
        public readonly array $delivered = [],
        public readonly array $unknown = [],
        string $reason = '',
        int $code = 0,
    ) {
        parent::__construct(\sprintf('The e-mail did not reach everybody: %d refused, %d delivered, %d unknown.%s', \count($refused), \count($delivered), \count($unknown), '' === $reason ? '' : ' ' . $reason), $code);
    }

    public function getDebug(): string
    {
        return $this->debug;
    }

    public function appendDebug(string $debug): void
    {
        $this->debug .= $debug;
    }
}
