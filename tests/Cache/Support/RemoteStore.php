<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cache\Support;

use Psr\Clock\ClockInterface;
use RuntimeException;
use Symfony\Component\Clock\NativeClock;

/**
 * A cache server that a test turns off, or fills up. It counts the times that
 * it was asked, and an entry leaves at its end.
 *
 * @internal
 */
final class RemoteStore
{
    public bool $up = true;

    public bool $full = false;

    public int $asked = 0;

    /** @var list<string> how the ids end that somebody else holds: they are not cleared */
    public array $held = [];

    /** How many times one that is held was asked for. */
    public int $waits = 0;

    /** @var array<string, array{value: string, until: ?int}> */
    private array $entries = [];

    public function __construct(private readonly ClockInterface $clock = new NativeClock()) {}

    public function get(string $id): ?string
    {
        $this->ask();
        $entry = $this->entries[$id] ?? null;

        return $entry === null || ($entry['until'] !== null && $entry['until'] <= $this->clock->now()->getTimestamp()) ? null : $entry['value'];
    }

    public function set(string $id, string $value, int $lifetime): void
    {
        $this->ask();

        if ($this->full) {
            throw new RuntimeException('no memory left');
        }

        $this->entries[$id] = ['value' => $value, 'until' => $lifetime > 0 ? $this->clock->now()->getTimestamp() + $lifetime : null];
    }

    public function drop(string $prefix, ?string $id = null): bool
    {
        $this->ask();

        foreach (array_keys($this->entries) as $known) {
            if ($id === null ? str_starts_with((string) $known, $prefix) : $known === $id) {
                foreach ($this->held as $end) {
                    if (str_ends_with((string) $known, $end)) {
                        ++$this->waits;

                        return false;
                    }
                }

                unset($this->entries[$known]);
            }
        }

        return true;
    }

    private function ask(): void
    {
        ++$this->asked;

        if (!$this->up) {
            throw new RuntimeException('connection refused');
        }
    }
}
