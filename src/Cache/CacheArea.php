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

/**
 * One kind of thing that the application keeps in the cache: its name, who
 * shares it, for how long it is kept and what it has to look like when it is
 * read back. Declare each area once, in the class that uses it:
 *
 *     CacheArea::ofCustomer('course_summary', seconds: 300, accepts: is_array(...))
 *
 * There is no area without a period, or without saying who shares it.
 *
 * A cache makes a reading faster and never decides: do not keep a permission, a
 * secret, or a value that a write needs.
 *
 * @api
 */
final readonly class CacheArea
{
    /**
     * @param Closure(mixed): bool $accepts
     */
    private function __construct(
        public string $name,
        public int $seconds,
        public bool $isShared,
        public int $format,
        private Closure $accepts,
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
    }

    /**
     * An area whose entries belong to one customer each. Reading one without
     * saying whose it is throws.
     *
     * @param Closure(mixed): bool $accepts whether a value has the shape of this area, such as `is_array(...)`
     * @param int                  $format  add 1 when the shape changes, so two versions of the program do not read each other
     */
    public static function ofCustomer(string $name, int $seconds, Closure $accepts, int $format = 1): self
    {
        return new self($name, $seconds, false, $format, $accepts);
    }

    /**
     * An area whose entries are the same for everybody, such as a currency.
     *
     * @param Closure(mixed): bool $accepts whether a value has the shape of this area, such as `is_string(...)`
     * @param int                  $format  add 1 when the shape changes, so two versions of the program do not read each other
     */
    public static function shared(string $name, int $seconds, Closure $accepts, int $format = 1): self
    {
        return new self($name, $seconds, true, $format, $accepts);
    }

    public function accepts(mixed $value): bool
    {
        return ($this->accepts)($value);
    }
}
