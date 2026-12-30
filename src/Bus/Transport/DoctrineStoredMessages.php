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

use Middag\Framework\Privacy\Contract\StoredMessagesInterface;
use Middag\Framework\Privacy\StoredMessage;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * The messages of the `doctrine://` transports. The ones of any other transport
 * are not read.
 *
 * @internal
 */
final readonly class DoctrineStoredMessages implements StoredMessagesInterface
{
    /**
     * @param ServiceProviderInterface<mixed> $transports by name
     * @param list<string>                    $failures   the names that keep what failed
     */
    public function __construct(
        private ServiceProviderInterface $transports,
        private array $failures,
    ) {}

    /**
     * @return iterable<StoredMessage>
     */
    public function messages(): iterable
    {
        $names = array_keys($this->transports->getProvidedServices());
        $read = [];

        // The failures first: two names may share a queue, and then it keeps what failed.
        foreach ([...array_intersect($names, $this->failures), ...array_diff($names, $this->failures)] as $name) {
            $transport = $this->transports->get($name);

            if (!$transport instanceof ClaimingDoctrineTransport || isset($read[$transport->queue()])) {
                continue;
            }

            $read[$transport->queue()] = true;

            yield from $transport->stored(\in_array($name, $this->failures, true));
        }
    }
}
