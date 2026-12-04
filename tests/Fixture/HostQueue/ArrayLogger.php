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

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Keeps what it was asked to log, by level.
 *
 * @internal
 */
final class ArrayLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string}> */
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message];
    }

    /**
     * @return list<string>
     */
    public function messages(?string $level = null): array
    {
        $messages = [];

        foreach ($this->records as $record) {
            if (null === $level || $record['level'] === $level) {
                $messages[] = $record['message'];
            }
        }

        return $messages;
    }
}
