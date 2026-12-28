<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * Turns on the detailed log (the level `debug`) of one part, for up to one hour.
 * It turns itself off.
 *
 * A part is the module of a channel of {@see LoggerFactory}, with all its
 * channels, or `app`, the default logger of a standalone application.
 *
 * The state is kept in the pool `cache.app`, so the other processes see it: a
 * worker that is already running, up to five seconds later. Servers that do not
 * share the pool are turned on one by one. When the pool cannot be read, or is
 * cleared, every part is off and the log goes on at its normal level. When it
 * cannot be written, {@see self::turnOn()} throws: nobody waits for lines that
 * would not come.
 *
 * @api
 */
final class DebugSwitch
{
    /** The longest time, in seconds. */
    public const int MAX_SECONDS = 3600;

    /** The part of the default logger of a standalone application. */
    public const string APP = 'app';

    /** For how many seconds a process trusts what it read. */
    private const int MEMORY = 5;

    /** @var array<string, array{int, int}> part => when to read again, until when it is on */
    private array $read = [];

    /**
     * @param CacheItemPoolInterface|Closure(): CacheItemPoolInterface $pool   a closure is called at the first question: a pool can itself need the logger
     * @param bool                                                     $always every part is on, as an application in debug mode
     */
    public function __construct(
        private readonly CacheItemPoolInterface|Closure $pool,
        private readonly ?ClockInterface $clock = null,
        private readonly bool $always = false,
    ) {}

    /**
     * @return DateTimeImmutable when it turns itself off
     *
     * @throws InvalidArgumentException      when the part is empty, or the time is not from 1 to {@see self::MAX_SECONDS} seconds
     * @throws MiddagInfrastructureException when the pool does not keep it
     */
    public function turnOn(string $part, int $seconds): DateTimeImmutable
    {
        if ($part === '') {
            throw new InvalidArgumentException('Say which part of the application gets the detailed log.');
        }

        if ($seconds < 1 || $seconds > self::MAX_SECONDS) {
            throw new InvalidArgumentException(sprintf('The detailed log of a part stays on from 1 to %d seconds, and not %d.', self::MAX_SECONDS, $seconds));
        }

        $until = $this->now() + $seconds;
        $item = $this->pool()->getItem($this->key($part));

        if (!$this->pool()->save($item->set($until)->expiresAfter($seconds))) {
            throw new MiddagInfrastructureException(sprintf('The detailed log of "%s" was not turned on: the cache did not keep it.', $part));
        }

        $this->read[$part] = [$this->now() + self::MEMORY, $until];

        return (new DateTimeImmutable())->setTimestamp($until);
    }

    /**
     * @throws MiddagInfrastructureException when the pool does not forget it
     */
    public function turnOff(string $part): void
    {
        unset($this->read[$part]);

        if (!$this->pool()->deleteItem($this->key($part))) {
            throw new MiddagInfrastructureException(sprintf('The detailed log of "%s" was not turned off: the cache still has it.', $part));
        }
    }

    /**
     * Never throws: the logger asks it.
     */
    public function isOn(string $part): bool
    {
        if ($this->always) {
            return true;
        }

        $now = $this->now();

        if (!isset($this->read[$part]) || $this->read[$part][0] <= $now) {
            // Before the reading, which can itself write a line.
            $this->read[$part] = [$now + self::MEMORY, 0];
            $this->read[$part][1] = $this->until($part);
        }

        return $this->read[$part][1] > $now;
    }

    private function until(string $part): int
    {
        try {
            $until = $this->pool()->getItem($this->key($part))->get();
        } catch (Throwable) {
            return 0;
        }

        return is_int($until) ? $until : 0;
    }

    private function pool(): CacheItemPoolInterface
    {
        return $this->pool instanceof Closure ? ($this->pool)() : $this->pool;
    }

    /** A part can have characters that a cache key cannot. */
    private function key(string $part): string
    {
        return 'log.debug.' . hash('xxh128', $part);
    }

    private function now(): int
    {
        return $this->clock?->now()->getTimestamp() ?? time();
    }
}
