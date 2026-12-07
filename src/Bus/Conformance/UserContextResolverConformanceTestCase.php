<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Conformance;

use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The user context conformance kit (FW-024): every host that tells the bus who
 * is acting through its own {@see UserContextResolverInterface} extends this
 * class and supplies a resolver plus a way to change the acting user.
 *
 * Work no user asked for (a CLI command, a cron or scheduler run) has no user,
 * even while the process holds an authenticated one: `actAsSystemWork()` puts
 * the host in that state after a user acted, and the resolver must answer null
 * (FW-008, "Who stamps the user context").
 *
 * `supportsStringIds()` answers for the host: false for a host whose user ids
 * are integers, which then proves the integer path with a large id instead of
 * a string one. It never skips a clause.
 *
 * @api
 */
abstract class UserContextResolverConformanceTestCase extends TestCase
{
    #[Test]
    final public function anAnonymousCallerHasNoUserId(): void
    {
        $resolver = $this->createResolver();

        $this->actAsAnonymous();

        $this->assertNull($resolver->getCurrentUserId());
    }

    #[Test]
    final public function anIntegerIdComesBackWithItsType(): void
    {
        $resolver = $this->createResolver();

        $this->actAsUser(42);

        $this->assertSame(42, $resolver->getCurrentUserId());
    }

    #[Test]
    final public function aLargeIdOrAStringIdComesBackWithItsType(): void
    {
        $resolver = $this->createResolver();
        $id = $this->supportsStringIds() ? '0b6f6d9e-3d1c-4f4e-9a52-6b0f1c2d3e4f' : 2147483647;

        $this->actAsUser($id);

        $this->assertSame($id, $resolver->getCurrentUserId());
    }

    #[Test]
    final public function theResolverFollowsTheActingUserWhenItChanges(): void
    {
        $resolver = $this->createResolver();

        $this->actAsUser(7);
        $this->assertSame(7, $resolver->getCurrentUserId());

        $this->actAsAnonymous();
        $this->assertNull($resolver->getCurrentUserId());

        $this->actAsUser(8);
        $this->assertSame(8, $resolver->getCurrentUserId());
    }

    #[Test]
    final public function systemWorkHasNoUserEvenWithAUserInTheProcess(): void
    {
        $resolver = $this->createResolver();

        $this->actAsUser(42);
        $this->assertSame(42, $resolver->getCurrentUserId());

        $this->actAsSystemWork();
        $this->assertNull($resolver->getCurrentUserId(), 'work no user asked for runs with no user');
    }

    abstract protected function createResolver(): UserContextResolverInterface;

    /**
     * Make the host act as nobody (no session, no logged-in user).
     */
    abstract protected function actAsAnonymous(): void;

    /**
     * Make the host act as this user.
     */
    abstract protected function actAsUser(int|string $id): void;

    /**
     * Make the host run work that no user asked for, as a CLI command, a cron
     * or a scheduler run does, while the user of the last `actAsUser()` stays
     * authenticated in the process where the host keeps one (Moodle's cron
     * user, a session still open).
     */
    abstract protected function actAsSystemWork(): void;

    /**
     * True when the host's user ids may be strings (a UUID).
     */
    protected function supportsStringIds(): bool
    {
        return true;
    }
}
