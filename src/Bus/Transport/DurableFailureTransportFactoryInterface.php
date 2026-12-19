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

use Middag\Framework\Bus\Conformance\DurableFailureTransportConformanceTestCase;
use Middag\Framework\Bus\DependencyInjection\DurableFailureTransports;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * A transport factory whose transports may be a failure transport of a host
 * queue: they keep a failed message until it is retried or removed.
 *
 * A host adapter checks the failure transport of each host queue at compile
 * time, before any factory exists, so the scheme is read through a static
 * method ({@see DurableFailureTransports::isDurable()}). The contract of the
 * transport the factory creates for a DSN of that scheme:
 *
 * - it implements {@see TransportInterface}, {@see ListableReceiverInterface}
 *   and {@see MessageCountAwareInterface}, which `messenger:failed:show`,
 *   `messenger:failed:retry` and `messenger:failed:remove` need;
 * - a message it was sent is still listed by a new transport over the same
 *   store, in another process, until `ack()` or `reject()` settles it;
 * - a retry that fails with retries left (the message sent again with its
 *   delay, then the copy that was retried acked) keeps the message;
 * - `supports()` accepts every DSN of the durable scheme.
 *
 * {@see DurableFailureTransportConformanceTestCase} proves the transport
 * side; every implementation extends it in its own suite.
 *
 * @template-covariant TTransport of TransportInterface
 *
 * @extends TransportFactoryInterface<TTransport>
 *
 * @api
 */
interface DurableFailureTransportFactoryInterface extends TransportFactoryInterface
{
    /**
     * The scheme of the DSNs whose transports are durable, with its `://`,
     * such as `moodle-failed://`. Lowercase, a letter first.
     */
    public static function durableScheme(): string;
}
