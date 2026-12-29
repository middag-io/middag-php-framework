<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Cache;

use Closure;
use InvalidArgumentException;
use JsonException;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Throwable;

/**
 * The cache of the application, by {@see CacheArea}: every entry has a period
 * and an owner, and what comes back is checked before it is used.
 *
 *     $summary = $cache->remember(self::SUMMARY, [$courseId, $locale], fn () => $this->read($courseId, $locale), owner: $customerId);
 *
 * An entry that expired, is broken, has another shape or another format counts
 * as absent, and the source is read. A cache that fails does the same, with a
 * line in the log: it never stops the work. An exception of the source reaches
 * the caller, and is not kept.
 *
 * It stays out of a transaction and rests after a failure, as the bound cache
 * does ({@see CacheBindings}). A library of others keeps using that one.
 *
 * @api
 */
final readonly class AreaCache
{
    public function __construct(
        private CacheInterface $cache,
        private ?LoggerInterface $logger = null,
    ) {}

    /**
     * The value of the entry, or the one that `$load` reads from the source.
     *
     * What the area does not accept is given to the caller and not kept. So is a
     * `null`, unless the area accepts it.
     *
     * @template T
     *
     * @param int|list<int|string>|string $id    everything that changes the answer, such as the record and the language. It is not readable in the key
     * @param Closure(): T                $load  reads the source; it answers data (text, numbers, booleans and arrays of them), never an object
     * @param null|int|string             $owner the customer that the entry belongs to, never empty or 0; null only for a shared area
     *
     * @return T
     *
     * @throws InvalidArgumentException when the customer is missing, or is given for a shared area, or the source answers an object
     */
    public function remember(CacheArea $area, array|int|string $id, Closure $load, int|string|null $owner = null): mixed
    {
        $key = self::key($area, $id, $owner);

        /** @var null|array{T} $loaded */
        $loaded = null;

        /** @var null|Throwable $failure */
        $failure = null;

        $keep = function (ItemInterface $item, bool &$save) use ($area, $load, &$loaded, &$failure): string {
            try {
                $loaded ??= [self::data($area, $load())];
            } catch (Throwable $throwable) {
                $failure = $throwable;

                throw $throwable;
            }

            $entry = $this->entry($area, $loaded[0]);
            $save = $entry !== null;
            $item->expiresAfter(self::secondsOf($area, $loaded[0]));

            return $entry ?? '';
        };

        try {
            $kept = self::read($area, $this->cache->get($key, $keep));

            // What is there does not serve, so it is replaced now.
            if ($loaded === null && $kept === null) {
                $this->cache->get($key, $keep, INF);
            }
        } catch (Throwable $throwable) {
            if ($failure instanceof Throwable) {
                throw $failure;
            }

            $kept = null;
            $this->failed($area, $throwable);
        }

        return ($loaded ?? $kept ?? [self::data($area, $load())])[0];
    }

    /**
     * Clear one entry. Inside a transaction it leaves the cache after the
     * commit. A cache that fails does not stop the caller: the period of the
     * area ends what was not cleared.
     *
     * @param int|list<int|string>|string $id    the same one of {@see self::remember()}
     * @param null|int|string             $owner the same one of {@see self::remember()}
     *
     * @throws InvalidArgumentException when the customer is missing, or is given for a shared area
     */
    public function forget(CacheArea $area, array|int|string $id, int|string|null $owner = null): void
    {
        $key = self::key($area, $id, $owner);

        try {
            $this->cache->delete($key);
        } catch (Throwable $throwable) {
            $this->failed($area, $throwable);
        }
    }

    /**
     * The name of an area may be read by who lists the keys. The owner and the
     * id may be data of a person, so they are not.
     *
     * @param int|list<int|string>|string $id
     */
    private static function key(CacheArea $area, array|int|string $id, int|string|null $owner): string
    {
        $owner = (string) $owner;

        // 0 is what a customer that nobody found becomes, and then many would share it.
        if (!$area->isShared && in_array(trim($owner), ['', '0'], true)) {
            throw new InvalidArgumentException(sprintf('An entry of the cache area "%s" belongs to a customer: say which one in $owner. Empty and 0 are no customer.', $area->name));
        }

        if ($area->isShared && $owner !== '') {
            throw new InvalidArgumentException(sprintf('The cache area "%s" is shared by everybody, and has no $owner.', $area->name));
        }

        // Of lengths, so two lists never make one text. 1 and '1' are the same id.
        $parts = array_map(static fn (int|string $part): string => strlen((string) $part) . ':' . $part, [$owner, ...(is_array($id) ? $id : [$id])]);

        return implode('.', [$area->name, $area->format, $area->isShared ? 'shared' : 'customer', hash('sha256', implode(',', $parts))]);
    }

    /**
     * For how long this entry is kept: up to one tenth less than the period, at
     * random. What does not exist has the shorter period of the area.
     */
    private static function secondsOf(CacheArea $area, mixed $value): int
    {
        $seconds = $value === null ? $area->absentSeconds : $area->seconds;

        return $seconds - random_int(0, intdiv($seconds, 10));
    }

    /**
     * The text to keep, or null when the value is not to be kept.
     */
    private function entry(CacheArea $area, mixed $value): ?string
    {
        if (!$area->accepts($value)) {
            if ($value !== null) {
                $this->logger?->warning('The source of the cache area "{area}" gave a value that the area does not accept, so it was not kept.', ['area' => $area->name]);
            }

            return null;
        }

        try {
            return json_encode(['value' => $value], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $jsonException) {
            $this->failed($area, $jsonException);

            return null;
        }
    }

    /**
     * What was kept, inside a list, or null when it counts as absent.
     *
     * @return null|array{mixed}
     */
    private static function read(CacheArea $area, mixed $entry): ?array
    {
        $kept = is_string($entry) ? json_decode($entry, true) : null;

        return is_array($kept) && array_key_exists('value', $kept) && $area->accepts($kept['value']) ? [$kept['value']] : null;
    }

    /**
     * The value of the source. An object would come back as an array on the
     * second reading, so it is refused on the first one, also while the cache is
     * off.
     */
    private static function data(CacheArea $area, mixed $value): mixed
    {
        foreach (is_array($value) ? $value : [$value] as $part) {
            if (is_array($part)) {
                self::data($area, $part);
            } elseif ($part !== null && !is_scalar($part)) {
                throw new InvalidArgumentException(sprintf('The cache area "%s" keeps data, and its source gave %s: give an array with what is needed of it.', $area->name, get_debug_type($part)));
            }
        }

        return $value;
    }

    private function failed(CacheArea $area, Throwable $throwable): void
    {
        $this->logger?->error('The cache area "{area}" could not use the cache: {error}', ['area' => $area->name, 'error' => $throwable->getMessage(), 'exception' => $throwable]);
    }
}
