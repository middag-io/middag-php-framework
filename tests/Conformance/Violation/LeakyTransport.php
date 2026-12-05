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

use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/**
 * A transport that accepts every envelope and every recipient.
 *
 * @internal
 */
final class LeakyTransport extends AbstractTransport
{
    /** @var list<SentMessage> */
    public array $sent = [];

    public function __toString(): string
    {
        return 'leaky://default';
    }

    protected function doSend(SentMessage $message): void
    {
        $this->sent[] = $message;
    }
}
