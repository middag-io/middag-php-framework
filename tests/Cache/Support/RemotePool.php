<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cache\Support;

use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\Marshaller\DefaultMarshaller;

/**
 * The pool of a {@see RemoteStore}, written as a host writes its own.
 *
 * @internal
 */
final class RemotePool extends AbstractAdapter
{
    public function __construct(private readonly RemoteStore $store, string $namespace = '')
    {
        parent::__construct($namespace);
    }

    protected function doFetch(array $ids): iterable
    {
        foreach ($ids as $id) {
            $value = $this->store->get($id);

            if ($value !== null) {
                yield $id => (new DefaultMarshaller())->unmarshall($value);
            }
        }
    }

    protected function doHave(string $id): bool
    {
        return $this->store->get($id) !== null;
    }

    protected function doClear(string $namespace): bool
    {
        return $this->store->drop($namespace);
    }

    protected function doDelete(array $ids): bool
    {
        $deleted = true;

        foreach ($ids as $id) {
            $deleted = $this->store->drop('', $id) && $deleted;
        }

        return $deleted;
    }

    protected function doSave(array $values, int $lifetime): array
    {
        foreach ((new DefaultMarshaller())->marshall($values, $failed) as $id => $value) {
            $this->store->set((string) $id, $value, $lifetime);
        }

        return $failed ?? [];
    }
}
