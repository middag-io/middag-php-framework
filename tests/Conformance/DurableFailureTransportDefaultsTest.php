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

use Middag\Framework\Bus\Conformance\DurableFailureTransportConformanceTestCase;
use Middag\Framework\Bus\Transport\DurableFailureTransportFactoryInterface;
use Middag\Framework\Tests\Fixture\FailureStore\ArrayFailureStore;
use Middag\Framework\Tests\Fixture\FailureStore\ArrayFailureTransport;
use Middag\Framework\Tests\Fixture\FailureStore\ArrayFailureTransportFactory;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The durable failure transport kit run against the reference transport of
 * the framework (`tests/Fixture/FailureStore`). The failure transports of
 * Moodle and WordPress extend the same kit over their own tables.
 *
 * @internal
 */
final class DurableFailureTransportDefaultsTest extends DurableFailureTransportConformanceTestCase
{
    private ?ArrayFailureStore $store = null;

    protected function createFailureTransport(): ListableReceiverInterface&MessageCountAwareInterface&TransportInterface
    {
        $this->store = new ArrayFailureStore();

        return new ArrayFailureTransport($this->store);
    }

    protected function reopenFailureTransport(): ListableReceiverInterface&MessageCountAwareInterface&TransportInterface
    {
        \assert($this->store instanceof ArrayFailureStore, 'createFailureTransport() runs first');

        return new ArrayFailureTransport($this->store);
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
