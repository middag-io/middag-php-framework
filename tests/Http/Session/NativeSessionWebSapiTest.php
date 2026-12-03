<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session;

use Middag\Framework\Http\Session\NativeSession;
use Middag\Framework\Http\Session\NativeSessionOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Opens a real session under PHP's built-in web server (the cli-server SAPI),
 * since start() is a no-op under the CLI SAPI PHPUnit runs in.
 *
 * @internal
 */
#[CoversClass(NativeSession::class)]
#[CoversClass(NativeSessionOptions::class)]
final class NativeSessionWebSapiTest extends TestCase
{
    /** @var null|resource */
    private $server;

    private string $dir = '';

    private int $port = 0;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mfw-native-session-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/sessions', 0o777, true);

        $autoload = var_export(\dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        file_put_contents($this->dir . '/router.php', <<<PHP
            <?php
            require {$autoload};
            if (isset(\$_GET['https'])) {
                \$_SERVER['HTTPS'] = 'on';
            }
            if (isset(\$_GET['strict'])) {
                ini_set('session.cookie_samesite', 'Strict');
            }
            \$session = new Middag\\Framework\\Http\\Session\\NativeSession();
            \$session->start();
            \$session->set('seen', true);
            echo session_id();
            PHP);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertIsString($name);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $process = proc_open(
            [
                \PHP_BINARY,
                '-d', 'session.save_path=' . $this->dir . '/sessions',
                '-d', 'session.use_strict_mode=0',
                '-d', 'session.cookie_httponly=0',
                '-d', 'session.cookie_samesite=',
                '-d', 'session.cookie_secure=0',
                '-S', '127.0.0.1:' . $this->port,
                $this->dir . '/router.php',
            ],
            [1 => ['file', $this->dir . '/server.log', 'a'], 2 => ['file', $this->dir . '/server.log', 'a']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->server = $process;

        for ($i = 0; $i < 100; ++$i) {
            $probe = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.1);

            if ($probe !== false) {
                fclose($probe);

                return;
            }

            usleep(50_000);
        }

        self::fail('The built-in web server did not start.');
    }

    protected function tearDown(): void
    {
        if (\is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }

        foreach (glob($this->dir . '/sessions/*') ?: [] as $file) {
            unlink($file);
        }

        foreach (glob($this->dir . '/*.*') ?: [] as $file) {
            unlink($file);
        }

        @rmdir($this->dir . '/sessions');
        @rmdir($this->dir);
    }

    #[Test]
    public function setsAnHttpOnlyLaxCookieOverPlainHttp(): void
    {
        $cookie = $this->sessionCookie($this->get('/'));

        $this->assertStringContainsStringIgnoringCase('; HttpOnly', $cookie);
        $this->assertStringContainsStringIgnoringCase('; SameSite=Lax', $cookie);
        $this->assertStringNotContainsStringIgnoringCase('; secure', $cookie);
    }

    #[Test]
    public function addsTheSecureFlagWhenTheRequestIsHttps(): void
    {
        $this->assertStringContainsStringIgnoringCase('; secure', $this->sessionCookie($this->get('/?https=1')));
    }

    #[Test]
    public function keepsASameSiteTheHostAlreadySet(): void
    {
        $this->assertStringContainsStringIgnoringCase('; SameSite=Strict', $this->sessionCookie($this->get('/?strict=1')));
    }

    #[Test]
    public function rejectsAnUnknownSessionIdFromTheClient(): void
    {
        $planted = str_repeat('a', 32);

        [$headers, $body] = $this->get('/', 'PHPSESSID=' . $planted);

        $this->assertNotSame($planted, $body);
        $this->assertStringNotContainsString($planted, $this->sessionCookie([$headers, $body]));
    }

    /**
     * @return array{list<string>, string}
     */
    private function get(string $path, ?string $cookie = null): array
    {
        $context = stream_context_create(['http' => [
            'header' => $cookie === null ? '' : 'Cookie: ' . $cookie,
            'ignore_errors' => true,
        ]]);

        // Read headers from the stream metadata: http_get_last_response_headers()
        // only exists from PHP 8.4 and the library supports 8.3.
        $stream = fopen('http://127.0.0.1:' . $this->port . $path, 'r', false, $context);
        $this->assertIsResource($stream, (string) file_get_contents($this->dir . '/server.log'));

        /** @var list<string> $headers */
        $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        $body = stream_get_contents($stream);
        fclose($stream);
        $this->assertIsString($body);

        return [$headers, $body];
    }

    /**
     * @param array{list<string>, string} $response
     */
    private function sessionCookie(array $response): string
    {
        foreach ($response[0] as $header) {
            if (stripos($header, 'Set-Cookie: PHPSESSID=') === 0) {
                return $header;
            }
        }

        self::fail('No session cookie in: ' . implode(' | ', $response[0]) . ' body: ' . $response[1]);
    }
}
