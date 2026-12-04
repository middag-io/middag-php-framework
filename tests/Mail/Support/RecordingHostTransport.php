<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Mail\Support;

use Middag\Framework\Mail\Transport\AbstractHostTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Recording host transport for tests.
 *
 * @internal
 */
final class RecordingHostTransport extends AbstractHostTransport
{
    /** @var list<Email> */
    public array $delivered = [];

    /** @var null|list<Address> */
    public ?array $accepted = null;

    public function __toString(): string
    {
        return 'recording://host';
    }

    protected function acceptedRecipients(Email $email): array
    {
        return $this->accepted ?? parent::acceptedRecipients($email);
    }

    protected function deliver(Email $email, Envelope $envelope): void
    {
        $this->delivered[] = $email;
    }
}
