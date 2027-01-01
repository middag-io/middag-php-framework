<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Schedule;

use Middag\Framework\Tests\Cases\Schedule\App\src\CaseClock;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;

/** The store of the locks that every process shares, with the time of the case. */
final class Locks implements PersistingStoreInterface
{
    /** @var array<string, array{token: string, seconds: float, until: float}> */
    private array $held = [];

    public function save(Key $key): void
    {
        $this->hold($key, 300.0);
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
        $this->hold($key, $ttl);
    }

    public function delete(Key $key): void
    {
        if ($this->exists($key)) {
            unset($this->held[(string) $key]);
        }
    }

    public function exists(Key $key): bool
    {
        return $this->holder((string) $key) === $this->token($key);
    }

    /** How many turns are taken. The lock of who looks at the clock is a short one. */
    public function turns(): int
    {
        return count(array_filter($this->held, static fn (array $lock): bool => $lock['seconds'] >= 3600 && $lock['until'] > CaseClock::$now));
    }

    private function hold(Key $key, float $seconds): void
    {
        $holder = $this->holder((string) $key);

        if ($holder !== null && $holder !== $this->token($key)) {
            throw new LockConflictedException();
        }

        $this->held[(string) $key] = ['token' => $this->token($key), 'seconds' => $seconds, 'until' => CaseClock::$now + $seconds];
    }

    private function holder(string $name): ?string
    {
        $lock = $this->held[$name] ?? null;

        return $lock !== null && $lock['until'] > CaseClock::$now ? $lock['token'] : null;
    }

    private function token(Key $key): string
    {
        if (!$key->hasState(self::class)) {
            $key->setState(self::class, bin2hex(random_bytes(8)));
        }

        return $key->getState(self::class);
    }
}
