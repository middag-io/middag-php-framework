<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Bus\Conformance\DurableFailureTransportConformanceTestCase;
use Middag\Framework\Bus\Transport\DurableFailureTransportFactoryInterface;
use Middag\Framework\Tests\Fixture\FailureStore\ArrayFailureStore;
use Middag\Framework\Tests\Fixture\FailureStore\ArrayFailureTransport;
use Middag\Framework\Tests\Fixture\FailureStore\ArrayFailureTransportFactory;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * A failure transport that keeps its failures in the process: a new
 * transport starts empty, so a failure does not outlive the worker that kept it.
 *
 * @internal
 */
final class DurableFailureTransportViolation extends DurableFailureTransportConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return ['aFailureOutlivesTheTransportThatKeptIt', 'aListedFailureIsFoundByItsId', 'aFailedRetryKeepsTheFailure', 'aRetryThatFailsForGoodKeepsTheFailure'];
    }

    protected function createFailureTransport(): ListableReceiverInterface&MessageCountAwareInterface&TransportInterface
    {
        return new ArrayFailureTransport(new ArrayFailureStore());
    }

    protected function reopenFailureTransport(): ListableReceiverInterface&MessageCountAwareInterface&TransportInterface
    {
        return new ArrayFailureTransport(new ArrayFailureStore());
    }

    protected function createFactory(): DurableFailureTransportFactoryInterface
    {
        return new ArrayFailureTransportFactory();
    }

    protected function dsn(): string
    {
        return ArrayFailureTransportFactory::SCHEME . 'default';
    }
}
