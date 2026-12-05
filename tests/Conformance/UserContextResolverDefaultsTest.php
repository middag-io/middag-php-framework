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
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Auth\SessionUserContextResolver;
use Middag\Framework\Tests\Http\Support\StandaloneSession;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\HttpFoundation\Session\Session;

/**
 * The user context kit run against the standalone default,
 * {@see SessionUserContextResolver}, over an in-memory session.
 *
 * @internal
 */
#[CoversNothing]
final class UserContextResolverDefaultsTest extends UserContextResolverConformanceTestCase
{
    private ?Session $session = null;

    private ?SessionAuthenticator $authenticator = null;

    protected function createResolver(): UserContextResolverInterface
    {
        return new SessionUserContextResolver($this->authenticator());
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
        $this->session ??= StandaloneSession::session();

        return $this->authenticator ??= StandaloneSession::authenticator($this->session);
    }
}
