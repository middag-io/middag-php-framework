<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Cache\Internal;

use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

use function serialize;

/**
 * The guard over a pool that is cleared by tag too.
 *
 * @internal
 */
final class TagAwareGuardedPool extends GuardedPool implements TagAwareAdapterInterface, TagAwareCacheInterface
{
    public function invalidateTags(array $tags): bool
    {
        $pool = $this->pool;

        return $pool instanceof TagAwareAdapterInterface
            && $this->clearing('tags ' . serialize($tags), static fn (): bool => $pool->invalidateTags($tags));
    }
}
