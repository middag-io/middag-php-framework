<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Http\Session\Conformance\HostSessionStorageConformanceTestCase;
use Middag\Framework\Http\Session\HostSessionStorage;
use Middag\Framework\Tests\Http\Session\Fixture\ArrayHostSessionStorage;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * A host whose store never receives what the session writes.
 *
 * @internal
 */
#[CoversNothing]
final class HostSessionStorageViolation extends HostSessionStorageConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return ['aWriteWhileTheHostSessionIsOpenReachesTheHostStore'];
    }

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
        return null;
    }
}
