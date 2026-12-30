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

use Generator;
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
     * The id of a message is the name of its transport and the id of its row.
     *
     * @return Generator<int, StoredMessage>
     */
    public function messages(?string $after = null): Generator
    {
        $transports = $this->queues();
        $colon = (int) strrpos((string) $after, ':');
        $name = substr((string) $after, 0, $colon);
        $row = isset($transports[$name]) ? substr((string) $after, $colon + 1) : null;

        foreach ($transports as $transport => [$queue, $failed]) {
            if ($row !== null && $transport !== $name) {
                continue;
            }

            yield from $queue->stored($transport, $failed, $row);
            $row = null;
        }
    }

    /**
     * Each queue once, and the ones that keep what failed last. Two names may share
     * a queue, and then it keeps what failed.
     *
     * @return array<string, array{ClaimingDoctrineTransport, bool}>
     */
    private function queues(): array
    {
        $queues = [];

        foreach (array_keys($this->transports->getProvidedServices()) as $name) {
            $transport = $this->transports->get($name);

            if ($transport instanceof ClaimingDoctrineTransport) {
                $failed = \in_array($name, $this->failures, true);
                $queues[$transport->queue()] = $failed || !isset($queues[$transport->queue()]) ? [(string) $name, $transport, $failed] : $queues[$transport->queue()];
            }
        }

        usort($queues, static fn (array $a, array $b): int => $a[2] <=> $b[2]);

        return array_combine(array_column($queues, 0), array_map(static fn (array $queue): array => [$queue[1], $queue[2]], $queues));
    }
}
