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

use Middag\Framework\Bus\Conformance\UserContextResolverConformanceTestCase;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Tests\Http\Support\StandaloneSession;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * A host resolver that casts the id to an integer, so a string id is lost.
 *
 * @internal
 */
#[CoversNothing]
final class UserContextResolverViolation extends UserContextResolverConformanceTestCase implements ViolatesTheKit
{
    private ?SessionAuthenticator $authenticator = null;

    public static function brokenClauses(): array
    {
        return ['aLargeIdOrAStringIdComesBackWithItsType'];
    }

    protected function createResolver(): UserContextResolverInterface
    {
        $authenticator = $this->authenticator();

        return new readonly class($authenticator) implements UserContextResolverInterface {
            public function __construct(private SessionAuthenticator $authenticator) {}

            public function getCurrentUserId(): ?int
            {
                $id = $this->authenticator->id();

                return null === $id ? null : (int) $id;
            }
        };
    }

    protected function actAsAnonymous(): void
    {
        $this->authenticator()->logout();
    }

    protected function actAsUser(int|string $id): void
    {
        $this->authenticator()->login($id);
    }

    private function authenticator(): SessionAuthenticator
    {
        return $this->authenticator ??= StandaloneSession::authenticator(StandaloneSession::session());
    }
}
