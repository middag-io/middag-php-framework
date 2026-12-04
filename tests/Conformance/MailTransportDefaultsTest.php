<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Mail\Conformance\MailTransportConformanceTestCase;
use Middag\Framework\Mail\Transport\AbstractHostTransport;
use Middag\Framework\Tests\Mail\Support\RecordingHostTransport;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * The mail transport kit run against the framework's {@see AbstractHostTransport}.
 *
 * @internal
 */
#[CoversNothing]
final class MailTransportDefaultsTest extends MailTransportConformanceTestCase
{
    private ?RecordingHostTransport $transport = null;

    protected function createTransport(): TransportInterface
    {
        return $this->transport = new RecordingHostTransport();
    }

    protected function delivered(): array
    {
        return $this->transport->delivered ?? [];
    }

    protected function acceptedRecipients(): array
    {
        return ['to@example.com'];
    }
}
