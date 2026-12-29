<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Queue\App\src;

use Fiber;
use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/** Stops in the middle of the work, and ends as the case says. A worker that dies never comes back. */
final class WorkHandler
{
    #[AsMessageHandler]
    public function plain(Plain $work): void
    {
        $this->work($work);
    }

    #[AsMessageHandler]
    public function receipt(Receipt $work): void
    {
        $this->work($work);
    }

    private function work(Work $work): void
    {
        $end = Fiber::suspend($work->id);

        match ($end['result']) {
            'done' => null,
            'fail' => throw new RuntimeException($end['code'] ?? 'unexpected_error'),
            // `hold`: the way that a handler has to leave the work for a person.
            'refuse', 'hold' => throw new UnrecoverableMessageHandlingException($end['code']),
            'later' => throw new RecoverableMessageHandlingException($end['code'], retryDelay: $end['seconds'] * 1000),
        };
    }
}
