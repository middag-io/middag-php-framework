<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session;

use Middag\Framework\Http\Session\HostSession;
use Middag\Framework\Http\Session\HostSessionInactiveException;
use Middag\Framework\Http\Session\HostSessionOwnedException;
use Middag\Framework\Tests\Http\Session\Fixture\ArrayHostSessionStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;

/**
 * The host session: the id belongs to the host unless the storage says
 * otherwise, a closed host session fails loud, and `save()` follows the storage.
 *
 * @internal
 */
#[CoversClass(HostSession::class)]
final class HostSessionTest extends TestCase
{
    #[Test]
    public function itIsASymfonySession(): void
    {
        $this->assertInstanceOf(Session::class, new HostSession(new ArrayHostSessionStorage()));
    }

    #[Test]
    public function migrateThrowsBeforeAnyChangeWhenTheHostOwnsTheId(): void
    {
        $storage = new ArrayHostSessionStorage();
        $session = new HostSession($storage);
        $session->set('name', 'value');

        $id = $storage->getId();

        try {
            $session->migrate(true);
            $this->fail('migrate() must throw');
        } catch (HostSessionOwnedException) {
            $this->assertSame('value', $session->get('name'));
            $this->assertSame($id, $storage->getId());
        }
    }

    #[Test]
    public function invalidateThrowsBeforeItClearsTheStorage(): void
    {
        $session = new HostSession(new ArrayHostSessionStorage());
        $session->set('name', 'value');

        try {
            $session->invalidate();
            $this->fail('invalidate() must throw');
        } catch (HostSessionOwnedException) {
            $this->assertSame('value', $session->get('name'), 'a plain Session would have wiped it before failing');
        }
    }

    #[Test]
    public function regenerateOnTheStorageIsBlockedToo(): void
    {
        $this->expectException(HostSessionOwnedException::class);

        (new ArrayHostSessionStorage())->regenerate();
    }

    #[Test]
    public function migrateAndInvalidateRunAsInSymfonyWhenTheStorageSupportsIt(): void
    {
        $storage = new ArrayHostSessionStorage(regenerate: true);
        $session = new HostSession($storage);
        $session->set('name', 'value');

        $id = $storage->getId();

        $session->migrate();
        $this->assertNotSame($id, $storage->getId());
        $this->assertSame('value', $session->get('name'));

        $session->invalidate();
        $this->assertNull($session->get('name'));
    }

    #[Test]
    public function aClosedHostSessionFailsLoudOnStartAndOnAWrite(): void
    {
        $storage = new ArrayHostSessionStorage();
        $session = new HostSession($storage);
        $storage->active = false;

        $this->assertFalse($storage->hostSessionActive());

        try {
            $storage->start();
            $this->fail('start() must throw');
        } catch (HostSessionInactiveException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(HostSessionInactiveException::class);
        $session->set('lost', 'value');
    }

    #[Test]
    public function saveIsEmptyOrPersistsAccordingToTheStorage(): void
    {
        $empty = new ArrayHostSessionStorage(save: false);
        $session = new HostSession($empty);
        $session->set('name', 'value');
        $session->save();
        $this->assertNull($empty->persisted('name'));

        $persisting = new ArrayHostSessionStorage(save: true);
        $session = new HostSession($persisting);
        $session->set('name', 'value');
        $session->save();
        $this->assertSame('value', $persisting->persisted('name'));
    }

    #[Test]
    public function theHostExceptionsAreFrameworkExceptionsThatAnswer500(): void
    {
        $this->assertSame(500, (new HostSessionOwnedException())->getStatusCode());
        $this->assertSame(500, (new HostSessionInactiveException())->getStatusCode());
    }
}
