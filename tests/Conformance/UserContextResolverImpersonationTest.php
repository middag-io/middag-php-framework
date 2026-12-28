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

use Middag\Framework\Bus\Conformance\UserContextResolverConformanceTestCase;
use Middag\Framework\Bus\Context\Impersonation;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Tests\Bus\Fixture\UserContext\SettableUserContextResolver;

/**
 * The user context kit run against a host where a person can act as another
 * one, inside one course.
 *
 * @internal
 */
final class UserContextResolverImpersonationTest extends UserContextResolverConformanceTestCase
{
    private SettableUserContextResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new SettableUserContextResolver();
    }

    protected function createResolver(): UserContextResolverInterface
    {
        return $this->resolver;
    }

    protected function actAsAnonymous(): void
    {
        $this->act(null, null);
    }

    protected function actAsUser(int|string $id): void
    {
        $this->act($id, null);
    }

    protected function actAsSystemWork(): void
    {
        $this->act(null, null);
    }

    protected function supportsImpersonation(): bool
    {
        return true;
    }

    protected function actAsAnother(int|string $actorId, int|string $userId): array
    {
        $this->act($userId, new Impersonation($actorId, ['course' => 3]));

        return ['course' => 3];
    }

    private function act(int|string|null $userId, ?Impersonation $impersonation): void
    {
        $this->resolver->userId = $userId;
        $this->resolver->impersonation = $impersonation;
    }
}
