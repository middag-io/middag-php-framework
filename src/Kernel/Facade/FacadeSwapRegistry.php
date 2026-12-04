<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Facade;

use Closure;
use InvalidArgumentException;
use LogicException;

/**
 * The swap overrides of the facade accessors of one container, read by the
 * decorator that {@see FacadeSwapPass} puts on every accessor id.
 *
 * Every rule about which swaps are accepted lives here, so a facade and a
 * direct call obey the same rules. The registry is a service of its container:
 * `Container::reset()` rebuilds it without overrides, and whoever resets the
 * container also clears the facade slots bound to it.
 *
 * @internal
 */
final class FacadeSwapRegistry
{
    /** @var array<string, object> */
    private array $overrides = [];

    /**
     * @param array<string, null|string> $accessors the swappable accessor ids, each with the class or interface an override must be an instance of (null: any object)
     */
    public function __construct(
        private readonly array $accessors,
    ) {}

    /**
     * Make `$instance` what every later resolution of `$id` returns.
     *
     * @throws LogicException           when `$id` is not a registered accessor
     * @throws InvalidArgumentException when `$instance` is not an instance of the accessor's type
     */
    public function swap(string $id, object $instance): void
    {
        if (!array_key_exists($id, $this->accessors)) {
            throw new LogicException(sprintf(
                'The facade accessor [%s] is not a registered accessor: add its facade to %s::register(), or tag its definition "%s".',
                $id,
                FacadeSwapPass::class,
                FacadeSwapPass::TAG,
            ));
        }

        $type = $this->accessors[$id];

        if ($type !== null && !$instance instanceof $type) {
            throw new InvalidArgumentException(sprintf(
                'Cannot swap the facade accessor [%s] with an instance of [%s]: it must be an instance of [%s].',
                $id,
                $instance::class,
                $type,
            ));
        }

        $this->overrides[$id] = $instance;
    }

    /**
     * Drop the override of `$id`; the original service comes back.
     */
    public function forget(string $id): void
    {
        unset($this->overrides[$id]);
    }

    /**
     * The override of `$id`, or the original service.
     *
     * @param Closure(): object $inner
     */
    public function resolve(string $id, Closure $inner): object
    {
        return $this->overrides[$id] ?? $inner();
    }
}
