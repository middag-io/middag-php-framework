<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Persistence\Query;

use InvalidArgumentException;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;

/**
 * Reads one page of a list that a screen or another system asks for.
 *
 * The page and the size come from outside, so the server sets the bounds: who
 * asks for more than the maximum receives the maximum, never an error, and a
 * number that is missing, zero or negative becomes the default. The
 * {@see Page} says the size that was used, and there is more while its
 * `page()` is below its `pages()`.
 *
 * The order never ties: `$lastOrder`, a column that does not repeat, is added
 * after the order of the query, so no row comes twice and none is lost
 * between two pages. An order that already has that column is left as it is.
 *
 * The column is written as it was given. On a join, name its table
 * (`orders.id`); on a grouped or distinct query, name a column that the query
 * selects.
 *
 * The library binds it with 20 and 100, and an application binds its own
 * numbers. The bounds hold only here: a query made inside the program has no
 * largest size. The query received does not change.
 *
 * @api
 */
final readonly class ListReader
{
    /**
     * @param int $default the size when nobody asks for one
     * @param int $max     the largest size of a page
     *
     * @throws InvalidArgumentException when a size is below 1, or the default is above the maximum
     */
    public function __construct(
        private int $default = 20,
        private int $max = 100,
    ) {
        if ($default < 1 || $max < $default) {
            throw new InvalidArgumentException(sprintf('The sizes of a list are at least 1, and the default is not above the maximum: got a default of %d and a maximum of %d.', $default, $max));
        }
    }

    /**
     * @template TModel of Model
     *
     * @param ModelQuery<TModel>|QueryBuilder $query
     * @param null|int                        $page      1-based, as it was asked for
     * @param null|int                        $size      rows in a page, as it was asked for
     * @param string                          $lastOrder a column that does not repeat
     *
     * @return ($query is QueryBuilder ? Page<array<string, mixed>> : Page<TModel>)
     */
    public function read(ModelQuery|QueryBuilder $query, ?int $page, ?int $size, string $lastOrder = 'id'): Page
    {
        $size = null === $size || $size < 1 ? $this->default : min($size, $this->max);
        // The offset of a page with an absurd number still fits an integer.
        $page = null === $page || $page < 1 ? 1 : min($page, intdiv(PHP_INT_MAX, $size));

        if ($query instanceof QueryBuilder) {
            $ordered = $query->hasOrderOn($lastOrder) ? $query : $query->clone()->orderBy($lastOrder);

            return $ordered->paginate($page, $size);
        }

        // As the last scope, it also sees the order that another scope adds.
        $ordered = clone $query;
        $ordered->withGlobalScope(self::class, static function (ModelQuery $scoped) use ($lastOrder): void {
            if (!$scoped->toBuilder()->hasOrderOn($lastOrder)) {
                $scoped->orderBy($lastOrder);
            }
        });

        return $ordered->paginate($page, $size);
    }
}
