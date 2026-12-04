<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Http\Session\Conformance\HostSessionStorageConformanceTestCase;
use Middag\Framework\Http\Session\HostSessionStorage;
use Middag\Framework\Tests\Http\Session\Fixture\ArrayHostSessionStorage;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBagInterface;
use Symfony\Component\HttpFoundation\Session\SessionBagProxy;

/**
 * The session kit run against a reference host storage that behaves like the
 * Moodle one: the host owns the id and closes the session, and `save()` is
 * empty. The kit's cases for a storage that owns its id and persists on `save()`
 * run in {@see HostSessionStorageOwnedByTheFrameworkTest}.
 *
 * @internal
 */
#[CoversNothing]
final class HostSessionStorageDefaultsTest extends HostSessionStorageConformanceTestCase
{
    protected function createStorage(): HostSessionStorage
    {
        return new ArrayHostSessionStorage(regenerate: false, save: false);
    }

    protected function closeHostSession(HostSessionStorage $storage): void
    {
        $this->assertInstanceOf(ArrayHostSessionStorage::class, $storage);
        $storage->active = false;
    }

    protected function persistedAttribute(HostSessionStorage $storage, string $name): mixed
    {
        $this->assertInstanceOf(ArrayHostSessionStorage::class, $storage);

        // The Moodle-like host writes through to its own store ($SESSION) and save() is empty,
        // so what the host holds is the live attributes, not the copy save() would make.
        $proxy = $storage->getBag('attributes');
        $this->assertInstanceOf(SessionBagProxy::class, $proxy);
        $bag = $proxy->getBag();
        $this->assertInstanceOf(AttributeBagInterface::class, $bag);

        return $bag->get($name);
    }
}
