<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Mail;

use Middag\Framework\Mail\Transport\AbstractHostTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/** The mail of a host that takes everything that the library lets through. */
final class HostTransport extends AbstractHostTransport
{
    /** @var list<string> */
    public array $to = [];

    public function __toString(): string
    {
        return 'host://';
    }

    protected function deliver(Email $email, Envelope $envelope): void
    {
        array_push($this->to, ...array_map(static fn (Address $address): string => $address->getAddress(), $envelope->getRecipients()));
    }
}
