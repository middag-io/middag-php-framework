<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Integration;

use Middag\Framework\Runtime\StandaloneApp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The example application of `tests/Fixtures/App`, composed by
 * {@see StandaloneApp} and served by PHP's built-in web server, answers real
 * HTTP requests with the security defaults of FW-025.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
final class StandaloneAppHttpTest extends TestCase
{
    private const string APP = __DIR__ . '/../Fixtures/App';

    /** @var array<string, array{0: resource, 1: int}> running servers by name: process and port */
    private static array $servers = [];

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(self::APP . '/var');
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$servers as [$process]) {
            proc_terminate($process);
            proc_close($process);
        }

        self::$servers = [];
    }

    #[Test]
    public function defaults(): void
    {
        $post = $this->request('secure', 'POST', '/write', ['Accept: application/json']);
        self::assertSame(403, $post['status'], 'a POST without a CSRF token');
        self::assertSame('csrf_token_mismatch', json_decode($post['body'], true, 512, \JSON_THROW_ON_ERROR)['error']);

        $session = $this->request('secure', 'GET', '/session');
        $cookie = $this->cookie($session, 'example_app_session');
        self::assertNotNull($cookie, 'the session cookie is sent');
        self::assertMatchesRegularExpression('/;\s*HttpOnly/i', $cookie);
        self::assertMatchesRegularExpression('/;\s*SameSite=lax/i', $cookie);
        self::assertMatchesRegularExpression('/;\s*path=\//i', $cookie);
        self::assertDoesNotMatchRegularExpression('/;\s*secure/i', $cookie, 'Secure follows the request, plain http here');

        $error = $this->request('secure', 'GET', '/boom', ['Accept: application/json']);
        self::assertSame(500, $error['status']);
        self::assertStringNotContainsString('hunter2', $error['body']);
        self::assertStringNotContainsString('RuntimeException', $error['body']);
        self::assertStringNotContainsString('HelloController', $error['body']);

        $dashboard = $this->request('secure', 'GET', '/dashboard', ['Accept: application/json']);
        self::assertSame(401, $dashboard['status'], 'a route without #[Auth] requires login with an authenticator');

        $hello = $this->request('secure', 'GET', '/');
        self::assertSame(200, $hello['status']);
        self::assertSame('nosniff', $this->header($hello, 'X-Content-Type-Options'));
        self::assertSame("frame-ancestors 'self'", $this->header($hello, 'Content-Security-Policy'));
        self::assertSame('SAMEORIGIN', $this->header($hello, 'X-Frame-Options'));
    }

    #[Test]
    public function withoutAnAuthenticatorRoutesArePublicAndAPostStillNeedsAToken(): void
    {
        $hello = $this->request('hello', 'GET', '/');
        self::assertSame(200, $hello['status']);
        self::assertSame('Hello, world!', $hello['body']);

        self::assertSame(200, $this->request('hello', 'GET', '/dashboard')['status']);
        self::assertSame(403, $this->request('hello', 'POST', '/write', ['Accept: application/json'])['status']);
    }

    #[Test]
    public function aListedModuleRegistersItsRoute(): void
    {
        $reports = $this->request('secure', 'GET', '/reports');

        self::assertSame(200, $reports['status']);
        self::assertSame('Reports (compiled)', $reports['body']);
    }

    #[Test]
    public function aRequestOverTheLimitIs429(): void
    {
        $statuses = [];

        foreach (range(1, 4) as $ignored) {
            $statuses[] = ($last = $this->request('limited', 'GET', '/'))['status'];
        }

        self::assertSame([200, 200, 200, 429], $statuses);
        self::assertGreaterThanOrEqual(1, (int) $this->header($last, 'Retry-After'));
    }

    /** PHP gives no field and no file of it, so the token is not there either. */
    #[Test]
    public function aFormLargerThanPhpAcceptsIsA413AndNotATokenThatIsMissing(): void
    {
        $json = ['Accept: application/json'];
        $large = 'a=' . str_repeat('x', 2048);

        self::assertSame(413, $this->request('small-form', 'POST', '/write', $json, $large)['status']);
        self::assertSame(403, $this->request('small-form', 'POST', '/write', $json, 'a=1')['status']);

        if (self::theServerOfPhpRefusesByItself()) {
            return;
        }

        self::assertSame(403, $this->request('small-form', 'POST', '/write', [...$json, 'Content-Type: application/json'], '{"' . $large . '":1}')['status'], 'PHP does not refuse JSON');
        self::assertSame(404, $this->request('small-form', 'POST', '/nowhere', $json, $large)['status']);
    }

    /** The fact behind the 413: over `post_max_size` PHP gives no field, and gives JSON whole. */
    #[Test]
    public function phpItselfRefusesAFormForItsSizeAndNotJson(): void
    {
        $form = 'a=' . str_repeat('x', 2048);
        $json = json_encode(['a' => str_repeat('x', 2048)], \JSON_THROW_ON_ERROR);
        $type = ['Content-Type: application/json'];
        self::assertSame(1, json_decode($this->request('php-alone', 'POST', '/', [], 'a=1')['body'], true, 512, \JSON_THROW_ON_ERROR)['fields']);

        if (self::theServerOfPhpRefusesByItself()) {
            self::assertSame(413, $this->request('php-alone', 'POST', '/', [], $form)['status']);
            self::assertSame(413, $this->request('php-alone', 'POST', '/', $type, $json)['status']);

            return;
        }

        self::assertSame(0, json_decode($this->request('php-alone', 'POST', '/', [], $form)['body'], true, 512, \JSON_THROW_ON_ERROR)['fields']);
        self::assertSame(\strlen($json), json_decode($this->request('php-alone', 'POST', '/', $type, $json)['body'], true, 512, \JSON_THROW_ON_ERROR)['body']);
    }

    #[Test]
    public function proxy(): void
    {
        $trusted = $this->request('trusted', 'GET', '/scheme', ['X-Forwarded-Proto: https']);
        self::assertSame(['secure' => true], json_decode($trusted['body'], true, 512, \JSON_THROW_ON_ERROR), 'behind a trusted proxy');

        $untrusted = $this->request('secure', 'GET', '/scheme', ['X-Forwarded-Proto: https']);
        self::assertSame(['secure' => false], json_decode($untrusted['body'], true, 512, \JSON_THROW_ON_ERROR), 'X-Forwarded-Proto of an untrusted client is ignored');

        self::assertSame(400, $this->request('secure', 'GET', '/', ['Host: evil.example.test'])['status'], 'an untrusted Host');
    }

    #[Test]
    public function inProductionARequestInClearGoesToHttps(): void
    {
        $read = $this->request('https', 'GET', '/hello?a=1');
        self::assertSame(301, $read['status']);
        self::assertSame('https://127.0.0.1/hello?a=1', $this->header($read, 'Location'));
        self::assertNull($this->cookie($read, '__Host-MIDDAGSESSID'));

        $write = $this->request('https', 'POST', '/hello');
        self::assertSame(308, $write['status']);

        $untrusted = $this->request('https', 'GET', '/hello', ['X-Forwarded-Proto: https']);
        self::assertSame(301, $untrusted['status'], 'Only a trusted proxy says that the request was encrypted.');

        $trusted = $this->request('https-trusted', 'GET', '/hello', ['X-Forwarded-Proto: https']);
        self::assertNotContains($trusted['status'], [301, 308]);
        self::assertSame('max-age=31536000', $this->header($trusted, 'Strict-Transport-Security'));
    }

    #[Test]
    public function sameSiteNoneReachesTheSessionCookieAndTheXsrfCookie(): void
    {
        $response = $this->request('samesite-none', 'GET', '/session', ['X-Forwarded-Proto: https']);

        $session = $this->cookie($response, 'example_app_session');
        self::assertNotNull($session, 'the session cookie is sent');
        self::assertMatchesRegularExpression('/;\s*SameSite=none/i', $session);
        self::assertMatchesRegularExpression('/;\s*secure/i', $session);

        $xsrf = $this->cookie($response, 'XSRF-TOKEN');
        self::assertNotNull($xsrf, 'the XSRF-TOKEN cookie is sent');
        self::assertMatchesRegularExpression('/;\s*SameSite=none/i', $xsrf);
        self::assertMatchesRegularExpression('/;\s*secure/i', $xsrf);
    }

    #[Test]
    public function theXsrfCookieTakesDomainAndForcedSecureFromTheCookieOption(): void
    {
        $response = $this->request('strict-cookie', 'GET', '/session');

        $session = $this->cookie($response, 'example_app_session');
        self::assertNotNull($session, 'the session cookie is sent');
        self::assertMatchesRegularExpression('/;\s*domain=example\.test/i', $session);
        self::assertMatchesRegularExpression('/;\s*secure/i', $session, 'secure: true forces Secure on plain http');
        self::assertMatchesRegularExpression('/;\s*SameSite=strict/i', $session);
        self::assertMatchesRegularExpression('/;\s*max-age=3600/i', $session);

        $xsrf = $this->cookie($response, 'XSRF-TOKEN');
        self::assertNotNull($xsrf, 'the XSRF-TOKEN cookie is sent');
        self::assertMatchesRegularExpression('/;\s*domain=example\.test/i', $xsrf);
        self::assertMatchesRegularExpression('/;\s*secure/i', $xsrf, 'secure: true forces Secure on plain http');
        self::assertMatchesRegularExpression('/;\s*SameSite=strict/i', $xsrf);
        self::assertMatchesRegularExpression('/;\s*path=\//i', $xsrf);
    }

    #[Test]
    public function theXsrfCookieTakesTheNameOfTheCookieOption(): void
    {
        $response = $this->request('named-xsrf', 'GET', '/session');

        $xsrf = $this->cookie($response, 'BILLING-XSRF-TOKEN');
        self::assertNotNull($xsrf, 'the XSRF cookie is sent under the name the application gave');
        self::assertMatchesRegularExpression('/;\s*path=\//i', $xsrf);
        self::assertNull($this->cookie($response, 'XSRF-TOKEN'), 'and not under the default name');
    }

    /**
     * From PHP 8.6 the built-in server answers 413 to any body over the limit, before
     * the script. PHP-FPM and Apache do not: they give what PHP 8.5 gives.
     */
    private static function theServerOfPhpRefusesByItself(): bool
    {
        return \PHP_VERSION_ID >= 80600;
    }

    /**
     * @param list<string> $headers
     *
     * @return array{status: int, headers: list<string>, body: string}
     */
    private function request(string $server, string $method, string $path, array $headers = [], ?string $body = null): array
    {
        $handle = curl_init(sprintf('http://127.0.0.1:%d%s', $this->server($server), $path));
        curl_setopt_array($handle, [
            \CURLOPT_CUSTOMREQUEST => $method,
            \CURLOPT_HTTPHEADER => $headers,
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_HEADER => true,
            \CURLOPT_TIMEOUT => 10,
        ] + ($body === null ? [] : [\CURLOPT_POSTFIELDS => $body]));
        $raw = curl_exec($handle);

        if (!\is_string($raw)) {
            throw new RuntimeException(curl_error($handle));
        }

        $size = (int) curl_getinfo($handle, \CURLINFO_HEADER_SIZE);
        $status = (int) curl_getinfo($handle, \CURLINFO_RESPONSE_CODE);
        $lines = preg_split('/\r\n/', trim(substr($raw, 0, $size))) ?: [];

        return ['status' => $status, 'headers' => $lines, 'body' => substr($raw, $size)];
    }

    /**
     * @param array{status: int, headers: list<string>, body: string} $response
     */
    private function header(array $response, string $name): ?string
    {
        foreach ($response['headers'] as $line) {
            if (0 === stripos($line, $name . ':')) {
                return trim(substr($line, \strlen($name) + 1));
            }
        }

        return null;
    }

    /**
     * @param array{status: int, headers: list<string>, body: string} $response
     */
    private function cookie(array $response, string $name): ?string
    {
        foreach ($response['headers'] as $line) {
            if (0 === stripos($line, 'Set-Cookie: ' . $name . '=')) {
                return $line;
            }
        }

        return null;
    }

    /**
     * Start one built-in server per configuration, once for the class.
     */
    private function server(string $name): int
    {
        if (isset(self::$servers[$name])) {
            return self::$servers[$name][1];
        }

        [$script, $environment] = match ($name) {
            'hello' => ['public/index.php', []],
            'secure' => ['public/secure.php', []],
            'trusted' => ['public/secure.php', ['FIXTURE_TRUST_PROXY' => '1']],
            'small-form' => ['public/secure.php', []],
            'php-alone' => ['public/post-size.php', []],
            'limited' => ['public/secure.php', ['FIXTURE_RATE_LIMIT' => '3']],
            'strict-cookie' => ['public/secure.php', ['FIXTURE_COOKIE' => 'strict']],
            'samesite-none' => ['public/secure.php', ['FIXTURE_TRUST_PROXY' => '1', 'FIXTURE_COOKIE' => 'none']],
            'https' => ['public/secure.php', ['FIXTURE_HTTPS' => '1']],
            'https-trusted' => ['public/secure.php', ['FIXTURE_HTTPS' => '1', 'FIXTURE_TRUST_PROXY' => '1']],
            'named-xsrf' => ['public/secure.php', ['FIXTURE_COOKIE' => 'named-xsrf']],
        };

        $port = $this->freePort();
        $process = proc_open(
            [\PHP_BINARY, ...(\in_array($name, ['small-form', 'php-alone'], true) ? ['-d', 'post_max_size=1K', '-d', 'display_errors=0', '-d', 'display_startup_errors=0'] : []), '-S', '127.0.0.1:' . $port, $script],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            realpath(self::APP) ?: self::APP,
            ['PATH' => (string) getenv('PATH'), ...$environment],
        );

        if (!\is_resource($process)) {
            throw new RuntimeException('The built-in server did not start.');
        }

        self::$servers[$name] = [$process, $port];

        for ($attempt = 0; $attempt < 100; ++$attempt) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);

            if (false !== $socket) {
                fclose($socket);

                return $port;
            }

            usleep(50_000);
        }

        throw new RuntimeException(sprintf('The built-in server on port %d did not answer.', $port));
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');

        if (false === $socket) {
            throw new RuntimeException('No free port.');
        }

        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($address, (int) strrpos($address, ':') + 1);
    }
}
