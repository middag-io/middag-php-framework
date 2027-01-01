<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Line;

use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Tests\Cases\CaseSet;
use Middag\Framework\Tests\Cases\Queue\QueueAdapter;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * The strategy of the waits of the library, and {@see QueueAdapter} for the time
 * that somebody asks for.
 */
final readonly class LineAdapter
{
    /** @param string $folder the application of the set `queue` */
    public function __construct(private string $folder) {}

    public function __destruct()
    {
        Draw::$percent = null;
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function wait_before(array $step): array
    {
        if (isset($step['asked'])) {
            return $this->asked($step['asked']);
        }

        Draw::$percent = $step['draw'];
        $envelope = new Envelope(new stdClass(), $step['failures'] > 1 ? [new RedeliveryStamp($step['failures'] - 1)] : []);

        $wait = TransportOptions::defaultRetryStrategy()->getWaitingTime($envelope);

        // The library counts in milliseconds. A part of a second is not lost on the way.
        return ['seconds' => $wait % 1000 === 0 ? intdiv($wait, 1000) : $wait / 1000];
    }

    /** @return array<string, mixed> */
    private function asked(int $seconds): array
    {
        $queue = new QueueAdapter(CaseSet::named('queue')->suite, $this->folder);
        $queue->enqueue(['at' => 0, 'id' => 'asked', 'type' => 'plain']);
        $attempt = $queue->claim(['at' => 0, 'id' => 'asked'])['attempt'];

        return ['seconds' => $queue->finish(['at' => 0, 'id' => 'asked', 'attempt' => $attempt, 'result' => 'later', 'code' => 'call', 'seconds' => $seconds])['available_at']];
    }
}
