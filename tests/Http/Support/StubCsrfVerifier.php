<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Support;

use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Http\Security\SafeRequest;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;

/**
 * A CSRF verifier with a fixed answer, constructible by the container. The
 * kernel harnesses bind one that accepts every request whenever a test binds
 * an authenticator and no verifier, so a test about something else is not
 * refused by a step it does not exercise. A test about CSRF binds its own.
 *
 * @internal
 */
final class StubCsrfVerifier implements CsrfTokenVerifierInterface
{
    /** @var list<string> the token ids asked of getToken(), in order */
    public array $asked = [];

    /** @var list<string> the token ids checked by isRequestValid(), in order */
    public array $checked = [];

    public function __construct(
        private readonly bool $valid = true,
    ) {}

    public function getToken(Request $request, string $tokenId): string
    {
        $this->asked[] = $tokenId;

        return 'token-' . count($this->asked);
    }

    public function isRequestValid(Request $request, string $tokenId): bool
    {
        $this->checked[] = $tokenId;

        return SafeRequest::check($request) || $this->valid;
    }

    /**
     * Binds the accepting stub when the container has an authenticator and no verifier.
     */
    public static function bindWhenMissing(ContainerBuilder $container, string $authenticatorId): void
    {
        if ($container->has($authenticatorId) && !$container->has(CsrfTokenVerifierInterface::class)) {
            $container->register(CsrfTokenVerifierInterface::class, self::class);
        }
    }
}
