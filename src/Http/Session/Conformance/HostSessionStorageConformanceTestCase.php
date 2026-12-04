<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Session\Conformance;

use Middag\Framework\Http\Session\HostSession;
use Middag\Framework\Http\Session\HostSessionInactiveException;
use Middag\Framework\Http\Session\HostSessionOwnedException;
use Middag\Framework\Http\Session\HostSessionStorage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The session conformance kit: every host adapter that supplies a
 * {@see HostSessionStorage} (a Moodle adapter, a WordPress adapter) extends this
 * class in its own test suite and supplies its storage through the abstract
 * hooks.
 *
 * The kit asserts the behaviour that matches what the storage answers to
 * `supportsRegenerate()` and `supportsSave()`:
 *
 * - `start()` and `getBag()` throw {@see HostSessionInactiveException} once the
 *   host session is closed, so a write is never lost without a sound;
 * - with `supportsRegenerate()` false, `regenerate()`, and `invalidate()` and
 *   `migrate()` of a {@see HostSession}, throw {@see HostSessionOwnedException}
 *   before they change anything; with it true they change the id and keep the
 *   data (`invalidate()` clears it);
 * - `save()` persists to the host store when `supportsSave()` is true and does
 *   nothing otherwise.
 *
 * @api
 */
abstract class HostSessionStorageConformanceTestCase extends TestCase
{
    #[Test]
    final public function anOpenHostSessionStartsAndKeepsAttributes(): void
    {
        $storage = $this->createStorage();
        $session = new HostSession($storage);

        $this->assertTrue($storage->hostSessionActive());
        $session->set('name', 'value');

        $this->assertSame('value', $session->get('name'));
        $this->assertTrue($session->isStarted());
    }

    #[Test]
    final public function aWriteWhileTheHostSessionIsOpenReachesTheHostStore(): void
    {
        $storage = $this->createStorage();
        $session = new HostSession($storage);
        $session->set('name', 'value');

        if ($storage->supportsSave()) {
            // The bags are persisted by save(), not before.
            $session->save();
        }

        $this->assertSame('value', $this->persistedAttribute($storage, 'name'));
    }

    #[Test]
    final public function startFailsLoudWhenTheHostSessionIsClosed(): void
    {
        $storage = $this->createStorage();
        $this->closeHostSession($storage);

        $this->assertFalse($storage->hostSessionActive());
        $this->expectException(HostSessionInactiveException::class);

        $storage->start();
    }

    #[Test]
    final public function aWriteFailsLoudWhenTheHostSessionIsClosed(): void
    {
        $storage = $this->createStorage();
        $session = new HostSession($storage);
        $this->closeHostSession($storage);

        $this->expectException(HostSessionInactiveException::class);

        $session->set('name', 'lost');
    }

    #[Test]
    final public function getBagFailsLoudWhenTheHostSessionIsClosed(): void
    {
        $storage = $this->createStorage();
        $session = new HostSession($storage);
        $this->closeHostSession($storage);

        $this->assertInstanceOf(HostSession::class, $session);
        $this->expectException(HostSessionInactiveException::class);

        $storage->getBag('attributes');
    }

    #[Test]
    final public function regenerateFollowsSupportsRegenerate(): void
    {
        $storage = $this->createStorage();
        $session = new HostSession($storage);
        $session->set('name', 'value');

        $id = $storage->getId();

        if (!$storage->supportsRegenerate()) {
            try {
                $storage->regenerate();
                $this->fail('regenerate() must throw when the host owns the session id.');
            } catch (HostSessionOwnedException) {
                $this->assertSame($id, $storage->getId());
                $this->assertSame('value', $session->get('name'));
            }

            return;
        }

        $storage->regenerate();

        $this->assertNotSame($id, $storage->getId());
        $this->assertSame('value', $session->get('name'));
    }

    #[Test]
    final public function migrateAndInvalidateFollowSupportsRegenerate(): void
    {
        $storage = $this->createStorage();
        $session = new HostSession($storage);
        $session->set('name', 'value');

        $id = $storage->getId();

        if (!$storage->supportsRegenerate()) {
            foreach ([static fn (HostSession $s): bool => $s->migrate(), static fn (HostSession $s): bool => $s->invalidate()] as $change) {
                try {
                    $change($session);
                    $this->fail('migrate() and invalidate() must throw when the host owns the session id.');
                } catch (HostSessionOwnedException) {
                    $this->assertSame('value', $session->get('name'), 'nothing was changed before the throw');
                    $this->assertSame($id, $storage->getId());
                }
            }

            return;
        }

        $session->migrate();
        $this->assertNotSame($id, $storage->getId());
        $this->assertSame('value', $session->get('name'), 'migrate() keeps the data');

        $session->invalidate();
        $this->assertNull($session->get('name'), 'invalidate() clears the data');
    }

    #[Test]
    final public function saveFollowsSupportsSave(): void
    {
        $storage = $this->createStorage();
        $session = new HostSession($storage);
        $session->set('name', 'value');

        $session->save();

        if ($storage->supportsSave()) {
            $this->assertSame('value', $this->persistedAttribute($storage, 'name'), 'save() persists to the host store');
        } else {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * A new storage whose host session is open.
     */
    abstract protected function createStorage(): HostSessionStorage;

    /**
     * Simulates the host closing its session.
     */
    abstract protected function closeHostSession(HostSessionStorage $storage): void;

    /**
     * What the host store holds for an attribute: after `save()` when the
     * storage supports it, at once otherwise (the host store is written
     * through); null when it holds nothing.
     */
    abstract protected function persistedAttribute(HostSessionStorage $storage, string $name): mixed;
}
