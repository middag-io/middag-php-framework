<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Kernel\Bootstrap\EnvConfigResolver;
use Middag\Framework\Kernel\ConfigOrigin;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;

/**
 * A resolver that drops the entity scope and answers every entity with
 * the global value. Its origin does not say which sources lost.
 *
 * @internal
 */
final readonly class IgnoresEntityScopeResolver implements ConfigResolverInterface
{
    public function __construct(private EnvConfigResolver $inner = new EnvConfigResolver()) {}

    public function get(string $key, ?string $entitySlug = null, string $default = '', bool $allowEmpty = false): string
    {
        return $this->inner->get($key, null, $default, $allowEmpty);
    }

    public function origin(string $key, ?string $entitySlug = null, bool $allowEmpty = false): ConfigOrigin
    {
        $origin = $this->inner->origin($key, null, $allowEmpty);

        return new ConfigOrigin($origin->source, $origin->name);
    }

    public function has(string $key, ?string $entitySlug = null): bool
    {
        return $this->inner->has($key);
    }
}
