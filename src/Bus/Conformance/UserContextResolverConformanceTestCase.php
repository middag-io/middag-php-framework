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

use LogicException;
use Middag\Framework\Bus\Context\Impersonation;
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
 * a string one. `supportsImpersonation()` does the same for a person who acts as
 * another, and every host has to answer it: a resolver that always names nobody
 * would pass if the kit supposed that the host has no such entry. Neither skips
 * a clause.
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

    #[Test]
    final public function aUserWhoActsForThemselvesHasOneName(): void
    {
        $resolver = $this->createResolver();

        $this->actAsUser(42);

        $this->assertNull($resolver->getImpersonation());

        $this->actAsAnonymous();

        $this->assertNull($resolver->getImpersonation());
    }

    #[Test]
    final public function aPersonWhoActsAsAnotherIsTheSecondName(): void
    {
        $resolver = $this->createResolver();

        if (!$this->supportsImpersonation()) {
            $this->actAsUser(42);
            $this->actAsSystemWork();
            $this->assertNull($resolver->getImpersonation(), 'a host with no such entry names nobody');

            return;
        }

        $limit = $this->actAsAnother(7, 42);

        $this->assertSame(42, $resolver->getCurrentUserId(), 'the work is of the other person');
        $impersonation = $resolver->getImpersonation();
        $this->assertInstanceOf(Impersonation::class, $impersonation);
        $this->assertSame(7, $impersonation->actorId, 'and this is who acts');
        $this->assertSame($limit, $impersonation->limit);

        $this->actAsUser(7);
        $this->assertNull($resolver->getImpersonation(), 'the entry ended');

        $this->actAsAnother(7, 42);
        $this->actAsSystemWork();
        $this->assertNull($resolver->getCurrentUserId());
        $this->assertNull($resolver->getImpersonation(), 'work no user asked for has no name at all');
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
     * True when a person can act as another one in this host ("log in as").
     * Then the host also overrides {@see actAsAnother()}.
     */
    abstract protected function supportsImpersonation(): bool;

    /**
     * Make one user act as another, with the limit the host gives to that entry.
     *
     * @return array<string, int|string> the limit the resolver has to answer
     */
    protected function actAsAnother(int|string $actorId, int|string $userId): array
    {
        throw new LogicException(sprintf('%s says that the host supports impersonation and does not override actAsAnother().', static::class));
    }

    /**
     * True when the host's user ids may be strings (a UUID).
     */
    protected function supportsStringIds(): bool
    {
        return true;
    }
}
