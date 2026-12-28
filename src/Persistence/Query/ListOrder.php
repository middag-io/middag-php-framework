<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Persistence\Query;

use InvalidArgumentException;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;

/**
 * The orders that a list offers, and the one in use.
 *
 * The order comes in the address, so the list declares which names it accepts.
 * A name or a direction that it does not know is ignored, and the default holds:
 * an old link still opens the list. {@see self::toArray()} says which order is in
 * use, and the page shows that one, never the one that was asked for.
 *
 *     $order = (new ListOrder(['name' => 'name', 'since' => 'created_at'], 'since', 'desc'))
 *         ->asked($request->query->get('sort'), $request->query->get('direction'));
 *     $page = $lists->read($order->applyTo(Order::query()), $number, $size);
 *
 * @api
 */
final readonly class ListOrder
{
    private string $current;

    private string $currentDirection;

    /**
     * @param array<string, string> $columns   name in the address => column of the query
     * @param string                $default   the name that holds when nobody asks
     * @param string                $direction the direction of the default: `asc` or `desc`
     *
     * @throws InvalidArgumentException when the default is not one of the names, or the direction is not one of the two
     */
    public function __construct(
        private array $columns,
        private string $default,
        private string $direction = 'asc',
        ?string $asked = null,
        ?string $askedDirection = null,
    ) {
        if (!isset($columns[$default])) {
            throw new InvalidArgumentException(sprintf('The default order "%s" is not one that the list declares: %s.', $default, implode(', ', array_keys($columns))));
        }

        if (!self::isDirection($direction)) {
            throw new InvalidArgumentException(sprintf('The direction of an order is "asc" or "desc", "%s" given.', $direction));
        }

        $known = $asked !== null && isset($columns[$asked]);
        $this->current = $known ? $asked : $default;
        $this->currentDirection = match (true) {
            $known && self::isDirection($askedDirection) => (string) $askedDirection,
            $this->current === $default => $direction,
            default => 'asc',
        };
    }

    /**
     * The same list with the order that the address asks for. Any value may come:
     * what is not a declared name leaves the default.
     */
    public function asked(mixed $name, mixed $direction = null): self
    {
        return new self(
            $this->columns,
            $this->default,
            $this->direction,
            is_string($name) ? $name : null,
            is_string($direction) ? strtolower($direction) : null,
        );
    }

    /**
     * The query with this order after the ones it has. The one received does not
     * change.
     *
     * @template TModel of Model
     *
     * @param ModelQuery<TModel>|QueryBuilder $query
     *
     * @return ($query is QueryBuilder ? QueryBuilder : ModelQuery<TModel>)
     */
    public function applyTo(ModelQuery|QueryBuilder $query): ModelQuery|QueryBuilder
    {
        $ordered = clone $query;
        $ordered->orderBy($this->columns[$this->current], $this->currentDirection);

        return $ordered;
    }

    /**
     * The order in use, as a table of `middag-io/ui` receives it in `sort`.
     *
     * @return array{column: string, direction: 'asc'|'desc'}
     */
    public function toArray(): array
    {
        return ['column' => $this->current, 'direction' => $this->currentDirection === 'desc' ? 'desc' : 'asc'];
    }

    private static function isDirection(?string $direction): bool
    {
        return $direction === 'asc' || $direction === 'desc';
    }
}
