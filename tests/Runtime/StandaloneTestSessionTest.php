<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Session\MockSessionCookieListener;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * In the test environment the mock session reaches the next request through
 * its cookie, as with Symfony's test client: the flash and the errors of a
 * redirect are shared on the request that follows it.
 *
 * @internal
 */
#[CoversClass(MockSessionCookieListener::class)]
final class StandaloneTestSessionTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/ComposedApp';

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function tearDown(): void
    {
        Environment::reset();
        InertiaManager::flush();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }

    #[Test]
    public function theFlashAndTheErrorsReachTheNextRequest(): void
    {
        AbstractFacade::setFacadeContainer(null);
        $app = StandaloneApp::create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test');

        $redirect = $this->send($app, Request::create('/remember'));
        self::assertSame(302, $redirect->getStatusCode());
        $cookies = $this->cookies($redirect);
        self::assertNotSame([], $cookies, 'the response carries the mock session cookie');

        $next = $this->send($app, Request::create('/recall', cookies: $cookies));
        $body = json_decode((string) $next->getContent(), true);

        self::assertSame(['Saved.'], $body['flash']['success'] ?? null);
        self::assertSame(['title' => ['Required.']], $this->messages($body['errors'] ?? []));

        $again = $this->send($app, Request::create('/recall', cookies: $cookies));
        $body = json_decode((string) $again->getContent(), true);

        self::assertSame([], $body['flash']['success'] ?? [], 'a flash is read once');
    }

    #[Test]
    public function aRequestWithoutTheCookieHasNoPreviousSession(): void
    {
        AbstractFacade::setFacadeContainer(null);
        $app = StandaloneApp::create(projectDir: self::APP, debug: true, authenticator: NoAuthenticator::None, accessDefault: AccessDefault::Public, environment: 'test');

        $this->send($app, Request::create('/remember'));
        $body = json_decode((string) $this->send($app, Request::create('/recall'))->getContent(), true);

        self::assertSame([], $body['flash']['success'] ?? []);
    }

    private function send(StandaloneApp $app, Request $request): Response
    {
        $response = $app->handle($request);
        $app->terminate($request, $response);

        return $response;
    }

    /**
     * @return array<string, string>
     */
    private function cookies(Response $response): array
    {
        $cookies = [];

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie instanceof Cookie && null !== $cookie->getValue() && !$cookie->isCleared()) {
                $cookies[$cookie->getName()] = $cookie->getValue();
            }
        }

        return $cookies;
    }

    /**
     * @param mixed $errors the serialized errors
     *
     * @return array<string, list<string>>
     */
    private function messages(mixed $errors): array
    {
        $messages = [];

        foreach (\is_array($errors) ? $errors : [] as $field => $entries) {
            foreach (\is_array($entries) ? $entries : [$entries] as $entry) {
                $messages[(string) $field][] = \is_array($entry) ? (string) ($entry['message'] ?? '') : (string) $entry;
            }
        }

        return $messages;
    }
}
