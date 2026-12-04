<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\HostQueue;

use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The failure transport of the host fixture: an in-memory transport whose writes
 * can be made to fail.
 *
 * @internal
 */
final class FailableInMemoryTransport extends InMemoryTransport
{
    public bool $failSends = false;

    public function send(Envelope $envelope): Envelope
    {
        if ($this->failSends) {
            throw new RuntimeException('the failure transport cannot be written');
        }

        return parent::send($envelope);
    }
}
