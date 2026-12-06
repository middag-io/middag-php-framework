<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Inertia\Support;

use Closure;
use Middag\Framework\Http\Inertia\SharedPropsProviderInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * A shared props provider that returns the props it was built with; a
 * `Closure(Request): mixed` value is called with the request and its result
 * is shared, so a test can return a lazy closure from it.
 *
 * @internal
 */
final readonly class FixedSharedProps implements SharedPropsProviderInterface
{
    /**
     * @param array<array-key, mixed> $props
     */
    public function __construct(
        private array $props,
    ) {}

    public function provide(Request $request): array
    {
        $props = [];

        foreach ($this->props as $key => $value) {
            $props[$key] = $value instanceof Closure ? $value($request) : $value;
        }

        // @var array<string, mixed> $props
        return $props;
    }
}
