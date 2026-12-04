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

/**
 * The session kit run against a reference host storage that lets the framework
 * own the session id and persists to the host store on `save()` (a WordPress
 * storage over user meta, for one).
 *
 * @internal
 */
#[CoversNothing]
final class HostSessionStorageOwnedByTheFrameworkTest extends HostSessionStorageConformanceTestCase
{
    protected function createStorage(): HostSessionStorage
    {
        return new ArrayHostSessionStorage(regenerate: true, save: true);
    }

    protected function closeHostSession(HostSessionStorage $storage): void
    {
        $this->assertInstanceOf(ArrayHostSessionStorage::class, $storage);
        $storage->active = false;
    }

    protected function persistedAttribute(HostSessionStorage $storage, string $name): mixed
    {
        $this->assertInstanceOf(ArrayHostSessionStorage::class, $storage);

        return $storage->persisted($name);
    }
}
