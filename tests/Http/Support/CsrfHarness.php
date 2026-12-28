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

use Middag\Framework\Http\Security\CsrfTokenVerifierFactory;
use Middag\Framework\Http\Security\SessionCsrfTokenStorage;
use Middag\Framework\Http\Security\SymfonyCsrfTokenVerifier;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The standalone CSRF pieces over one in-memory session, for a test: the
 * storage, the factory and the Symfony verifier. Requests are same-origin
 * (`https://app.example.test`) unless the test says otherwise.
 *
 * @internal
 */
final readonly class CsrfHarness
{
    public const string ORIGIN = 'https://app.example.test';

    public Session $session;

    public SessionCsrfTokenStorage $storage;

    public CsrfTokenVerifierFactory $factory;

    public SymfonyCsrfTokenVerifier $verifier;

    public function __construct(string $namespace = SessionCsrfTokenStorage::DEFAULT_NAMESPACE)
    {
        $this->session = new Session(new MockArraySessionStorage());
        $this->storage = new SessionCsrfTokenStorage($this->session, $namespace);
        $this->factory = new CsrfTokenVerifierFactory($this->storage);
        $this->verifier = new SymfonyCsrfTokenVerifier($this->factory);
    }

    /**
     * @param array<string, mixed> $parameters
     * @param array<string, mixed> $server
     */
    public function request(string $method = 'POST', string $uri = self::ORIGIN . '/resource', array $parameters = [], array $server = [], ?string $content = null): Request
    {
        $request = Request::create($uri, $method, $parameters, [], [], $server, $content);
        $request->setSession($this->session);
        // A visitor that already has a session.
        $request->cookies->set($this->session->getName(), 'known');

        return $request;
    }

    /**
     * A POST that carries the token of `$tokenId` in the `X-CSRF-Token` header.
     */
    public function signed(string $tokenId = 'middag', string $uri = self::ORIGIN . '/resource'): Request
    {
        $request = $this->request('POST', $uri);
        $request->headers->set('X-CSRF-Token', $this->verifier->getToken($request, $tokenId));

        return $request;
    }
}
