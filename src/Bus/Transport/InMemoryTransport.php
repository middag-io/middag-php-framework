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

use Middag\Framework\Bus\Command\CommandWorker;
use Middag\Framework\Bus\Contract\TransportInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport as SymfonyInMemoryTransport;

/**
 * In-process queue transport: enqueues messages in memory; a {@see CommandWorker}
 * drains them later, in the same process.
 *
 * Default async {@see TransportInterface} binding for deterministic tests and for
 * the "enqueue during the request, drain at the end" pattern — true async
 * semantics without a broker. The work does NOT run at dispatch time; something
 * must call {@see CommandWorker::drain()}. (For inline execution, route the
 * message to no transport at all — the bus then handles it synchronously.)
 *
 * It is Symfony Messenger's in-memory transport, with its contract:
 * `send()` adds a {@see TransportMessageIdStamp}; a message sent with a
 * {@see DelayStamp} is returned by `get()` only once its delay has passed
 * (on the optional PSR-20 clock, the system clock by default); `ack()` and
 * `reject()` remove a message by that id and throw a Messenger
 * `LogicException` for an envelope without it; `getSent()`,
 * `getAcknowledged()`, `getRejected()` and `reset()` expose and clear the
 * history; an optional Messenger serializer encodes what is stored.
 *
 * `get()` returns every message that is due, as symfony/messenger 7.4 does:
 * from 8.1 Symfony's receiver takes a fetch-size hint that defaults to one
 * message, and this class asks for all of them, so one worker pass drains
 * the queue on both lines.
 *
 * State is per-instance and lost at process end. For durable async, bind a
 * persistent transport (Redis, Doctrine, AMQP, a host queue) on the same seam.
 *
 * @api
 */
final class InMemoryTransport extends SymfonyInMemoryTransport implements TransportInterface
{
    /**
     * @return iterable<Envelope>
     */
    public function get(): iterable
    {
        // symfony/messenger 8.1+ reads an optional fetch size (default 1)
        // through func_get_arg(); 7.4 declares no parameter and ignores it.
        // @phpstan-ignore arguments.count
        return parent::get(PHP_INT_MAX);
    }
}
