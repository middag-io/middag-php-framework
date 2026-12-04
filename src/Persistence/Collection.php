<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Persistence;

use ArrayAccess;
use ArrayIterator;
use BackedEnum;
use Closure;
use Countable;
use IteratorAggregate;
use JsonSerializable;
use LogicException;
use Stringable;
use Traversable;

/**
 * The framework's ordered, immutable collection of models (FW-013).
 *
 * A subset of `Illuminate\Support\Collection` (plus the model collection's
 * `Illuminate\Database\Eloquent\Collection::find()`, `modelKeys()` and
 * `load()`): a method with a Laravel name behaves as that method does, one at
 * a time. It is not an ArrayObject and it never changes after construction;
 * every transforming method returns a new instance of the same class.
 *
 * @template TKey of array-key
 * @template TValue
 *
 * @implements ArrayAccess<TKey, TValue>
 * @implements IteratorAggregate<TKey, TValue>
 *
 * @api
 */
class Collection implements ArrayAccess, Countable, IteratorAggregate, JsonSerializable
{
    /**
     * @param array<TKey, TValue> $items
     */
    public function __construct(
        protected array $items = [],
    ) {}

    /**
     * @return array<TKey, TValue>
     */
    public function all(): array
    {
        return $this->items;
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    public function isNotEmpty(): bool
    {
        return $this->items !== [];
    }

    /**
     * The first item (that passes $filter, called with `($item, $key)`), or the
     * default; a Closure default is called (Laravel `Arr::first()`).
     *
     * @return null|TValue
     */
    public function first(?callable $filter = null, mixed $default = null): mixed
    {
        if ($filter === null) {
            foreach ($this->items as $item) {
                return $item;
            }

            return $this->value($default);
        }

        foreach ($this->items as $key => $item) {
            if ($filter($item, $key)) {
                return $item;
            }
        }

        return $this->value($default);
    }

    /**
     * The last item (that passes $filter), or the default (Laravel `Arr::last()`).
     *
     * @return null|TValue
     */
    public function last(?callable $filter = null, mixed $default = null): mixed
    {
        if ($filter === null) {
            return $this->items === [] ? $this->value($default) : end($this->items);
        }

        foreach (array_reverse($this->items, true) as $key => $item) {
            if ($filter($item, $key)) {
                return $item;
            }
        }

        return $this->value($default);
    }

    /**
     * Keys are preserved; the callback receives `($item, $key)`.
     *
     * @param callable(TValue, TKey): mixed $callback
     *
     * @return static<TKey, mixed>
     */
    public function map(callable $callback): static
    {
        $result = [];
        foreach ($this->items as $key => $item) {
            $result[$key] = $callback($item, $key);
        }

        return new static($result); // @phpstan-ignore-line — same class, new items
    }

    /**
     * Keys are preserved. With a callback it receives `($item, $key)`; without
     * one the falsy items are dropped.
     *
     * @param null|callable(TValue, TKey): bool $callback
     *
     * @return static<TKey, TValue>
     */
    public function filter(?callable $callback = null): static
    {
        if ($callback === null) {
            return new static(array_filter($this->items)); // @phpstan-ignore-line — same class, new items
        }

        return new static(array_filter($this->items, $callback, ARRAY_FILTER_USE_BOTH)); // @phpstan-ignore-line — same class, new items
    }

    /**
     * Calls the callback with `($item, $key)`; a callback that returns `false`
     * stops the iteration. Returns this same collection.
     *
     * @param callable(TValue, TKey): mixed $callback
     */
    public function each(callable $callback): static
    {
        foreach ($this->items as $key => $item) {
            if ($callback($item, $key) === false) {
                break;
            }
        }

        return $this;
    }

    /**
     * The callback receives `($carry, $item, $key)`; $initial starts the carry.
     *
     * @param callable(mixed, TValue, TKey): mixed $callback
     */
    public function reduce(callable $callback, mixed $initial = null): mixed
    {
        $result = $initial;
        foreach ($this->items as $key => $item) {
            $result = $callback($result, $item, $key);
        }

        return $result;
    }

    /**
     * The `$value` path (dots descend) of every item, as a Collection. With
     * `$key` the result is keyed by that path, else it is a list.
     *
     * @return static<array-key, mixed>
     */
    public function pluck(string $value, ?string $key = null): static
    {
        $result = [];
        foreach ($this->items as $item) {
            $itemValue = $this->dataGet($item, $value);

            if ($key === null) {
                $result[] = $itemValue;

                continue;
            }

            $result[$this->arrayKey($this->dataGet($item, $key))] = $itemValue;
        }

        return new static($result); // @phpstan-ignore-line — same class, new items
    }

    /**
     * Key the items by a path or by a callback `($item, $key)`; a later item
     * with the same key replaces the earlier one.
     *
     * @param callable|string $keyBy
     *
     * @return static<array-key, TValue>
     */
    public function keyBy(callable|string $keyBy): static
    {
        $result = [];
        foreach ($this->items as $key => $item) {
            $resolved = is_string($keyBy) ? $this->dataGet($item, $keyBy) : $keyBy($item, $key);
            $result[$this->arrayKey($resolved)] = $item;
        }

        return new static($result); // @phpstan-ignore-line — same class, new items
    }

    /**
     * Group by a path or a callback `($item, $key)`. Each group is a Collection
     * of this class; a boolean group key becomes 0 or 1. With $preserveKeys
     * the groups keep the original keys, else they are lists.
     *
     * @param callable|string $groupBy
     *
     * @return static<array-key, static<array-key, TValue>>
     */
    public function groupBy(callable|string $groupBy, bool $preserveKeys = false): static
    {
        $groups = [];
        foreach ($this->items as $key => $item) {
            $groupKey = $this->arrayKey(is_string($groupBy) ? $this->dataGet($item, $groupBy) : $groupBy($item, $key));

            if ($preserveKeys) {
                $groups[$groupKey][$key] = $item;
            } else {
                $groups[$groupKey][] = $item;
            }
        }

        return new static(array_map(static fn (array $group): static => new static($group), $groups)); // @phpstan-ignore-line — same class, new items
    }

    /**
     * @return static<int, TValue>
     */
    public function values(): static
    {
        return new static(array_values($this->items)); // @phpstan-ignore-line — same class, new items
    }

    /**
     * Laravel's `contains()` forms:
     * - a callable (not a function-name string): true when it returns truthy for an item;
     * - one value: a Model argument compares by class and primary key and a scalar
     *   matches a model item's primary key (`Eloquent\Collection::contains()`); a
     *   non-model item compares loosely (`Support\Collection::contains()`);
     * - a key and a value: an item whose key path loosely equals the value;
     * - a key, an operator and a value: `=`, `==`, `!=`, `<>`, `<`, `>`, `<=`, `>=`, `===`, `!==`.
     */
    public function contains(mixed $key, mixed $operator = null, mixed $value = null): bool
    {
        if (func_num_args() === 1) {
            if (!is_string($key) && is_callable($key)) {
                foreach ($this->items as $itemKey => $item) {
                    if ($key($item, $itemKey)) {
                        return true;
                    }
                }

                return false;
            }

            if ($key instanceof Model) {
                foreach ($this->items as $item) {
                    if ($item instanceof Model && $item::class === $key::class && $item->getKey() == $key->getKey()) {
                        return true;
                    }
                }

                return false;
            }

            // Eloquent\Collection::contains($key): a scalar is a model key, so a
            // Model item matches by its primary key; other items keep the base
            // Support\Collection loose comparison.
            foreach ($this->items as $item) {
                if ($item instanceof Model ? $item->getKey() == $key : $item == $key) {
                    return true;
                }
            }

            return false;
        }

        $path = (string) $key;
        $comparison = func_num_args() === 2 ? '=' : (string) $operator;
        $expected = func_num_args() === 2 ? $operator : $value;

        foreach ($this->items as $item) {
            if ($this->compare($this->dataGet($item, $path), $comparison, $expected)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The model collection's `find()`: a primary key or a Model returns the
     * model or the default; an array of keys returns a Collection (keys are
     * kept, an empty array gives an empty collection).
     *
     * @param array<mixed>|Model|scalar $key
     *
     * @return ($key is array<mixed> ? static<TKey, TValue> : null|TValue)
     */
    public function find(mixed $key, mixed $default = null): mixed
    {
        if ($key instanceof Model) {
            $key = $key->getKey();
        }

        if (is_array($key)) {
            if ($key === []) {
                return new static(); // @phpstan-ignore-line — same class, empty
            }

            return new static(array_filter( // @phpstan-ignore-line — same class, new items
                $this->items,
                static fn (mixed $model): bool => $model instanceof Model && in_array($model->getKey(), $key, false),
            ));
        }

        foreach ($this->items as $model) {
            if ($model instanceof Model && $model->getKey() == $key) {
                return $model;
            }
        }

        return $this->value($default);
    }

    /**
     * The primary key of every model, keys preserved.
     *
     * @return array<TKey, mixed>
     */
    public function modelKeys(): array
    {
        return array_map(static fn (mixed $model): mixed => $model instanceof Model ? $model->getKey() : null, $this->items);
    }

    /**
     * Eager-load the relations onto the models, one query per relation (Laravel
     * `Eloquent\Collection::load()`). The models change; the collection does not.
     */
    public function load(string ...$relations): static
    {
        $first = $this->first();

        if ($relations !== [] && $first instanceof Model) {
            $first->newQuery()->with(...$relations)->eagerLoadRelations(array_values($this->items));
        }

        return $this;
    }

    /**
     * A model through its own `toArray()` (it honours `$hidden` and `$visible`),
     * a collection through its own, anything else as it is. Keys are kept.
     *
     * @return array<TKey, mixed>
     */
    public function toArray(): array
    {
        return array_map(static function (mixed $item): mixed {
            if ($item instanceof self || $item instanceof Model) {
                return $item->toArray();
            }

            return $item;
        }, $this->items);
    }

    /**
     * What `json_encode()` sees (Laravel `jsonSerialize()`): each item through
     * its `jsonSerialize()` or `toArray()`. Keys are kept, so a collection that
     * lost its sequential keys (after `filter()`) encodes as an object.
     *
     * @return array<TKey, mixed>
     */
    public function jsonSerialize(): array
    {
        return array_map(static function (mixed $item): mixed {
            if ($item instanceof JsonSerializable) {
                return $item->jsonSerialize();
            }

            return $item;
        }, $this->items);
    }

    /**
     * @return ArrayIterator<TKey, TValue>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->items);
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->items[$offset]);
    }

    /**
     * @return TValue
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->items[$offset];
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new LogicException('A Collection is immutable: build a new one with map(), filter() or values().');
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new LogicException('A Collection is immutable: build a new one with map(), filter() or values().');
    }

    private function value(mixed $value): mixed
    {
        return $value instanceof Closure ? $value() : $value;
    }

    /**
     * Laravel `data_get()` for one path: dots descend through arrays, models
     * (attributes, then relations, as `$model->name`) and objects.
     */
    private function dataGet(mixed $target, string $path): mixed
    {
        foreach (explode('.', $path) as $segment) {
            if (is_array($target)) {
                if (!array_key_exists($segment, $target)) {
                    return null;
                }

                $target = $target[$segment];
            } elseif ($target instanceof self) {
                $target = $target->all()[$segment] ?? null;
            } elseif ($target instanceof Model) {
                $target = $target->{$segment};
            } elseif (is_object($target) && isset($target->{$segment})) {
                $target = $target->{$segment};
            } else {
                return null;
            }
        }

        return $target;
    }

    private function arrayKey(mixed $key): int|string
    {
        return match (true) {
            is_int($key), is_string($key) => $key,
            is_bool($key) => (int) $key,
            $key instanceof BackedEnum => $key->value,
            $key instanceof Stringable => (string) $key,
            is_float($key) => (int) $key,
            default => '',
        };
    }

    private function compare(mixed $retrieved, string $operator, mixed $expected): bool
    {
        return match ($operator) {
            '=', '==' => $retrieved == $expected,
            '!=', '<>' => $retrieved != $expected,
            '<' => $retrieved < $expected,
            '>' => $retrieved > $expected,
            '<=' => $retrieved <= $expected,
            '>=' => $retrieved >= $expected,
            '===' => $retrieved === $expected,
            '!==' => $retrieved !== $expected,
            default => throw new LogicException(sprintf('Unknown comparison operator "%s".', $operator)),
        };
    }
}
