<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Mail\Conformance\MailTransportConformanceTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * A host transport that delivers to recipients it cannot reach.
 *
 * @internal
 */
#[CoversNothing]
final class MailTransportViolation extends MailTransportConformanceTestCase implements ViolatesTheKit
{
    private ?LeakyTransport $transport = null;

    public static function brokenClauses(): array
    {
        return ['anEnvelopeRecipientOutsideTheAcceptedListIsRefusedAndNothingIsDelivered'];
    }

    protected function createTransport(): TransportInterface
    {
        return $this->transport = new LeakyTransport();
    }

    protected function delivered(): array
    {
        return $this->transport->sent ?? [];
    }

    protected function acceptedRecipients(): array
    {
        return ['to@example.com'];
    }
}
