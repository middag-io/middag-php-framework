<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Support;

use Closure;
use Middag\Framework\Http\Contract\SessionGenerationStoreInterface;
use Throwable;

/**
 * An in-memory store that counts its reads, can fail, and can let another call
 * in right after an advance.
 *
 * @internal
 */
final class ScriptedGenerationStore implements SessionGenerationStoreInterface
{
    public int $reads = 0;

    public ?Throwable $failure = null;

    /** @var null|Closure(self): void */
    public ?Closure $afterAdvance = null;

    /** @var array<int|string, int> */
    private array $generations = [];

    public function current(int|string $userId): int
    {
        ++$this->reads;

        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        return $this->generations[$userId] ?? 0;
    }

    public function advance(int|string $userId): int
    {
        $generation = $this->generations[$userId] = ($this->generations[$userId] ?? 0) + 1;

        if ($this->afterAdvance instanceof Closure) {
            ($this->afterAdvance)($this);
        }

        return $generation;
    }
}
