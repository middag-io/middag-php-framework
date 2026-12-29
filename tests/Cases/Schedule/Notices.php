<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Schedule;

use Psr\Log\AbstractLogger;
use Stringable;

/** What the library tells about a run that was skipped, or that a person asked for. */
final class Notices extends AbstractLogger
{
    /** @var list<string> */
    private array $skipped = [];

    /** @var list<string> */
    private array $askedBy = [];

    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        if (isset($context['schedule']) && str_contains((string) $message, 'was skipped')) {
            $this->skipped[] = $context['schedule'];
        }

        if (isset($context['by'])) {
            $this->askedBy[] = $context['by'];
        }
    }

    /** @return list<string> the schedules skipped since the last time */
    public function skipped(): array
    {
        $skipped = $this->skipped;
        $this->skipped = [];

        return $skipped;
    }

    public function askedBy(): ?string
    {
        return array_pop($this->askedBy);
    }
}
