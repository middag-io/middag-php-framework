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

use InvalidArgumentException;
use Middag\Framework\Http\EventListener\HttpsRedirectListener;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\StandaloneBootstrap;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\SecurityHeaders;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The security headers of the standalone composition (FW-025, Security
 * headers): the value object refuses a list or a max age the headers cannot
 * carry, and every non-default value reaches the response of the app.
 *
 * @internal
 */
#[CoversClass(SecurityHeaders::class)]
#[CoversClass(HttpsRedirectListener::class)]
#[CoversClass(StandaloneApp::class)]
#[CoversClass(StandaloneBootstrap::class)]
final class SecurityHeadersTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/App';

    protected function setUp(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Environment::reset();
        $this->releaseSlots();
        (new Filesystem())->remove(self::APP . '/var');
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('invalidHeaders')]
    public function aValueTheHeadersCannotCarryIsRefused(array $arguments, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new SecurityHeaders(...$arguments);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidHeaders(): iterable
    {
        yield 'an empty list' => [['frameAncestors' => []], "use [\"'none'\"] to refuse every frame"];

        yield 'an empty source' => [['frameAncestors' => ['']], 'non-empty string'];

        yield 'a source with a space' => [['frameAncestors' => ["'self' https://a.example.test"]], 'without spaces, ";" or ","'];

        yield 'a source with a semicolon' => [['frameAncestors' => ["'self'; script-src *"]], 'without spaces, ";" or ","'];

        yield 'a source with a comma' => [['frameAncestors' => ['https://a.example.test,https://b.example.test']], 'without spaces, ";" or ","'];

        yield 'a negative max age' => [['hstsMaxAge' => -1], 'The HSTS max age cannot be negative.'];
    }

    #[Test]
    public function theBoundaryValuesAreAccepted(): void
    {
        self::assertSame(
            ['frame_ancestors' => ["'none'"], 'referrer_policy' => null, 'hsts_max_age' => 0, 'redirect_to_https' => null],
            (new SecurityHeaders(["'none'"], null, 0))->toArray(),
        );
    }

    #[Test]
    public function theDefaultsReachTheResponse(): void
    {
        $response = $this->get(new SecurityHeaders());

        self::assertSame("frame-ancestors 'self'", $response->headers->get('Content-Security-Policy'));
        self::assertSame('SAMEORIGIN', $response->headers->get('X-Frame-Options'));
        self::assertSame('strict-origin-when-cross-origin', $response->headers->get('Referrer-Policy'));
        self::assertSame('max-age=31536000', $response->headers->get('Strict-Transport-Security'));
    }

    #[Test]
    public function customFrameAncestorsReachTheCspAndDropXFrameOptions(): void
    {
        $response = $this->get(new SecurityHeaders(frameAncestors: ["'self'", 'https://lms.example.test']));

        self::assertSame("frame-ancestors 'self' https://lms.example.test", $response->headers->get('Content-Security-Policy'));
        self::assertFalse($response->headers->has('X-Frame-Options'), 'X-Frame-Options cannot express a list');

        $this->tearDown();
        $none = $this->get(new SecurityHeaders(frameAncestors: ["'none'"]));

        self::assertSame("frame-ancestors 'none'", $none->headers->get('Content-Security-Policy'));
        self::assertSame('DENY', $none->headers->get('X-Frame-Options'));
    }

    #[Test]
    public function aNullReferrerPolicyOmitsTheHeader(): void
    {
        $response = $this->get(new SecurityHeaders(referrerPolicy: null));

        self::assertFalse($response->headers->has('Referrer-Policy'));

        $this->tearDown();
        self::assertSame('no-referrer', $this->get(new SecurityHeaders(referrerPolicy: 'no-referrer'))->headers->get('Referrer-Policy'));
    }

    #[Test]
    public function aNullMaxAgeSendsNoHstsAndACustomOneIsSentAsIs(): void
    {
        self::assertFalse($this->get(new SecurityHeaders(hstsMaxAge: null))->headers->has('Strict-Transport-Security'), 'null sends no HSTS on a secure request outside debug');

        $this->tearDown();
        self::assertSame('max-age=60', $this->get(new SecurityHeaders(hstsMaxAge: 60))->headers->get('Strict-Transport-Security'));
    }

    #[Test]
    public function outsideProductionARequestInClearGoesToHttpsWhenTheApplicationAsks(): void
    {
        self::assertSame(200, $this->plain(new SecurityHeaders(), 'GET')->getStatusCode());

        $this->tearDown();
        $read = $this->plain(new SecurityHeaders(redirectToHttps: true), 'GET');

        self::assertSame(301, $read->getStatusCode());
        self::assertSame('https://localhost/?a=1', $read->headers->get('Location'));

        $this->tearDown();
        self::assertSame(308, $this->plain(new SecurityHeaders(redirectToHttps: true), 'POST')->getStatusCode());
    }

    private function plain(SecurityHeaders $headers, string $method): Response
    {
        return $this->app($headers)->handle(Request::create('http://localhost/?a=1', $method));
    }

    /**
     * A secure request to an app outside debug, where every header applies.
     */
    private function get(SecurityHeaders $headers): Response
    {
        $response = $this->app($headers)->handle(Request::create('https://localhost/'));
        self::assertSame(200, $response->getStatusCode());

        return $response;
    }

    private function app(SecurityHeaders $headers): StandaloneApp
    {
        $this->releaseSlots();

        return StandaloneApp::create(
            projectDir: self::APP,
            authenticator: NoAuthenticator::None,
            debug: false,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            logger: new NullLogger(),
            securityHeaders: $headers,
        );
    }

    private function releaseSlots(): void
    {
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }
}
