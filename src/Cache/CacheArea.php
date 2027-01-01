<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Cache;

use Closure;
use InvalidArgumentException;

/**
 * One kind of thing that the application keeps in the cache: its name, who
 * shares it, for how long it is kept and what it has to look like when it is
 * read back. Declare each area once, in the class that uses it:
 *
 *     CacheArea::ofCustomer('course_summary', seconds: 300, accepts: is_array(...))
 *
 * There is no area without a period, or without saying who shares it.
 *
 * The period is the maximum: each entry ends up to one tenth of it earlier, at
 * random, so the ones made together do not end together. An area that accepts
 * `null` also keeps what does not exist, for less time ({@see self::$absentSeconds}).
 *
 * A cache makes a reading faster and never decides: do not keep a permission, a
 * secret, or a value that a write needs.
 *
 * @api
 */
final readonly class CacheArea
{
    /** For how many seconds a `null` is kept, in an area that accepts it. */
    public int $absentSeconds;

    /**
     * @param Closure(mixed): bool $accepts
     */
    private function __construct(
        public string $name,
        public int $seconds,
        public bool $isShared,
        public int $format,
        private Closure $accepts,
        ?int $absentSeconds,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $name) !== 1) {
            throw new InvalidArgumentException(sprintf('The name of a cache area is in snake_case, with up to 64 characters: "%s" is not.', $name));
        }

        if ($seconds < 1) {
            throw new InvalidArgumentException(sprintf('The cache area "%s" says for how many seconds an entry is kept, 1 or more.', $name));
        }

        if ($format < 1) {
            throw new InvalidArgumentException(sprintf('The format of the cache area "%s" is a number, 1 or more.', $name));
        }

        if ($absentSeconds !== null && ($absentSeconds < 1 || $absentSeconds > $seconds)) {
            throw new InvalidArgumentException(sprintf('The cache area "%s" keeps what does not exist for 1 second or more, and never for longer than its period of %d.', $name, $seconds));
        }

        if ($absentSeconds !== null && !$accepts(null)) {
            throw new InvalidArgumentException(sprintf('The cache area "%s" does not accept null, so what does not exist is never kept: remove $absentSeconds, or accept null.', $name));
        }

        $this->absentSeconds = $absentSeconds ?? max(1, intdiv($seconds, 10));
    }

    /**
     * An area whose entries belong to one customer each. Reading one without
     * saying whose it is throws.
     *
     * @param Closure(mixed): bool $accepts       whether a value has the shape of this area, such as `is_array(...)`
     * @param int                  $format        add 1 when the shape changes, so two versions of the program do not read each other
     * @param null|int             $absentSeconds for how many seconds a `null` is kept, in an area that accepts it; null is one tenth of the period
     */
    public static function ofCustomer(string $name, int $seconds, Closure $accepts, int $format = 1, ?int $absentSeconds = null): self
    {
        return new self($name, $seconds, false, $format, $accepts, $absentSeconds);
    }

    /**
     * An area whose entries are the same for everybody, such as a currency.
     *
     * @param Closure(mixed): bool $accepts       whether a value has the shape of this area, such as `is_string(...)`
     * @param int                  $format        add 1 when the shape changes, so two versions of the program do not read each other
     * @param null|int             $absentSeconds for how many seconds a `null` is kept, in an area that accepts it; null is one tenth of the period
     */
    public static function shared(string $name, int $seconds, Closure $accepts, int $format = 1, ?int $absentSeconds = null): self
    {
        return new self($name, $seconds, true, $format, $accepts, $absentSeconds);
    }

    public function accepts(mixed $value): bool
    {
        return ($this->accepts)($value);
    }
}
