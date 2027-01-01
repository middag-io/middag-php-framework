<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Cache\App\src;

use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Marshaller\DefaultMarshaller;

/** A pool of Symfony over {@see Store}, as the one of Redis is over its server. */
final class CasePool extends AbstractAdapter
{
    public static function create(): AdapterInterface
    {
        $pool = new self('cases');

        // Each reading is another request, so no number of a group is remembered.
        return Store::$tags ? new TagAwareAdapter($pool, knownTagVersionsTtl: 0) : $pool;
    }

    protected function doFetch(array $ids): iterable
    {
        foreach ($ids as $id) {
            $value = Store::get($id);

            if ($value !== null) {
                yield $id => (new DefaultMarshaller())->unmarshall($value);
            }
        }
    }

    protected function doHave(string $id): bool
    {
        return Store::get($id) !== null;
    }

    protected function doClear(string $namespace): bool
    {
        Store::answer();
        Store::$entries = array_filter(Store::$entries, static fn (string $id): bool => !str_starts_with($id, $namespace), ARRAY_FILTER_USE_KEY);

        return true;
    }

    protected function doDelete(array $ids): bool
    {
        Store::answer();
        Store::$entries = array_diff_key(Store::$entries, array_flip($ids));

        return true;
    }

    protected function doSave(array $values, int $lifetime): array
    {
        foreach ((new DefaultMarshaller())->marshall($values, $failed) as $id => $value) {
            Store::set((string) $id, $value, $lifetime);
        }

        return $failed ?? [];
    }
}
