<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Integration;

use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\DependencyInjection\CsrfServices;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * A composition with no authenticator and a session still checks CSRF
 * (FW-021): an unsafe request must carry a valid token, or it gets 403 with
 * `csrf_token_mismatch`. The kernel is the real one, composed through
 * `CsrfServices`, over a session built directly (the session registration is a
 * separate piece).
 *
 * @internal
 */
final class CsrfWithoutAuthenticatorTest extends TestCase
{
    private const string ORIGIN = 'https://app.example.test';

    private Session $session;

    /** @var list<string> */
    private array $ran = [];

    protected function setUp(): void
    {
        InertiaManager::flush();
        $this->session = new Session(new MockArraySessionStorage());
    }

    protected function tearDown(): void
    {
        InertiaManager::flush();
    }

    #[Test]
    public function aPostWithoutATokenGets403CsrfTokenMismatch(): void
    {
        $response = $this->send($this->kernel(), 'POST', '/write', json: true);

        self::assertSame(403, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('csrf_token_mismatch', $body['error']);
        self::assertSame([], $this->ran, 'the action did not run');
    }

    #[Test]
    public function aGetHandsOutTheCookieAndTheEchoedTokenIsAccepted(): void
    {
        $kernel = $this->kernel();

        $page = $this->send($kernel, 'GET', '/page');

        self::assertSame(200, $page->getStatusCode());
        self::assertTrue($this->session->isStarted());
        $cookie = $this->xsrfCookie($page);
        self::assertNotNull($cookie);
        self::assertSame($cookie, InertiaManager::getShared()['csrfToken'], 'the cookie carries the value of the prop');

        $write = $this->send($kernel, 'POST', '/write', headers: ['X-XSRF-TOKEN' => $cookie], json: true);

        self::assertSame(200, $write->getStatusCode());
        self::assertSame(['page', 'write'], $this->ran);
    }

    #[Test]
    public function aFormFieldWithAValidTokenIsAccepted(): void
    {
        $kernel = $this->kernel();
        $token = $this->xsrfCookie($this->send($kernel, 'GET', '/page'));
        self::assertNotNull($token);

        $response = $this->send($kernel, 'POST', '/write', parameters: ['_token' => $token]);

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function aValidTokenFromAnotherOriginIsRefused(): void
    {
        $kernel = $this->kernel();
        $token = $this->xsrfCookie($this->send($kernel, 'GET', '/page'));
        self::assertNotNull($token);

        $response = $this->send($kernel, 'POST', '/write', headers: ['X-XSRF-TOKEN' => $token, 'Origin' => 'https://evil.example.test'], json: true);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['page'], $this->ran, 'only the GET ran, never the write');
    }

    #[Test]
    public function aRouteThatOptedOutIsOpenAndNeverStartsTheSession(): void
    {
        $response = $this->send($this->kernel(), 'POST', '/hook', json: true);

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($this->session->isStarted());
        self::assertNull($this->xsrfCookie($response));
    }

    #[Test]
    public function withoutASessionNoCsrfStepExists(): void
    {
        $kernel = KernelHarness::create()
            ->route('write', '/write', fn (): Response => $this->action('write'), ['POST'])
            ->build();

        $response = $kernel->handleRequest(Request::create(self::ORIGIN . '/write', 'POST'));

        self::assertSame(200, $response->getStatusCode(), 'neither an authenticator nor a session is bound');
        self::assertNull($this->xsrfCookie($response));
    }

    private function action(string $name): Response
    {
        $this->ran[] = $name;

        return new Response($name);
    }

    private function kernel(): KernelHarness
    {
        $session = $this->session;

        return KernelHarness::create()
            ->route('page', '/page', fn (): Response => $this->action('page'), ['GET'])
            ->route('write', '/write', fn (): Response => $this->action('write'), ['POST'])
            ->route('hook', '/hook', #[Csrf(disabled: true)] fn (): Response => $this->action('hook'), ['POST'])
            ->service(SessionInterface::class, $session)
            ->configure(static function (ContainerBuilder $container): void {
                $container->setParameter(CsrfServices::SESSION_BOUND_PARAMETER, true);
                CsrfServices::register($container);
            })
            ->build();
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $parameters
     */
    private function send(KernelHarness $kernel, string $method, string $path, array $headers = [], array $parameters = [], bool $json = false): Response
    {
        $request = Request::create(self::ORIGIN . $path, $method, $parameters);
        $request->setSession($this->session);
        // A visitor that already has a session.
        $request->cookies->set($this->session->getName(), 'known');

        if ($json) {
            $request->headers->set('Accept', 'application/json');
        }

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $kernel->handleRequest($request);
    }

    private function xsrfCookie(Response $response): ?string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ('XSRF-TOKEN' === $cookie->getName()) {
                return $cookie->getValue();
            }
        }

        return null;
    }
}
