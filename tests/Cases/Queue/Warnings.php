<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Queue;

use Psr\Log\AbstractLogger;
use Stringable;

/** The log of every worker, where whoever operates the application is warned. */
final class Warnings extends AbstractLogger
{
    /** @var list<array{type: string, mayHaveHappened: bool}> since the last time somebody read it */
    private array $new = [];

    /** @var array<string, true> the types that already had a warning */
    private array $known = [];

    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        if ($level === 'warning' && str_contains((string) $message, 'declare it with #[Delivery]')) {
            $this->new[] = ['type' => QueueAdapter::typeOf($context['class']), 'mayHaveHappened' => str_contains((string) $message, 'the work may have run')];
        }
    }

    /** @return array{warned: list<string>, may_have_happened: list<string>} */
    public function read(): array
    {
        $warned = [];
        $happened = [];

        foreach ($this->new as $warning) {
            if (!isset($this->known[$warning['type']])) {
                $warned[] = $warning['type'];
                $this->known[$warning['type']] = true;
            }

            if ($warning['mayHaveHappened']) {
                $happened[] = $warning['type'];
            }
        }

        $this->new = [];

        return ['warned' => $warned, 'may_have_happened' => $happened];
    }
}
