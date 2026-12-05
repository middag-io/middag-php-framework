<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Conformance;

use Middag\Framework\Http\Contract\ResponseEmitterInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The response emitter conformance kit (FW-024): every host that sends a
 * response through its own {@see ResponseEmitterInterface}
 * extends this class.
 *
 * The clauses are about `header()` and `flush()`, which PHP ignores under the
 * CLI, so each one runs in a child `php -S` process (a web SAPI) that requires
 * `hostBootstrapFile()`, builds the emitter from `emitterExpression()` and emits
 * one response. The host supplies:
 *
 * - `hostBootstrapFile()`: absolute path of a PHP file that prepares the host
 *   (autoload, constants) and may define nothing that needs a request;
 * - `emitterExpression()`: a PHP expression that evaluates to the emitter, for
 *   example `new \Acme\Host\Emitter()`.
 *
 * The rules are those of a host emitter: the first value of a header replaces
 * what the host already sent and later values append, `Set-Cookie` always
 * appends, the body goes out through `sendContent()` (so a stream streams and
 * the response is never cast to a string), nothing calls
 * `fastcgi_finish_request()` or `flush()`, and with headers already sent the
 * body still goes out.
 *
 * @api
 */
abstract class ResponseEmitterConformanceTestCase extends TestCase
{
    private const string MARKER = '--kit-end--';

    /** @var null|resource */
    private $process;

    private string $directory = '';

    private int $port = 0;

    protected function tearDown(): void
    {
        if (\is_resource($this->process)) {
            proc_terminate($this->process, 9);
            proc_close($this->process);
            $this->process = null;
        }

        foreach (glob($this->directory . '/*') ?: [] as $file) {
            @unlink($file);
        }

        if ('' !== $this->directory) {
            @rmdir($this->directory);
        }

        parent::tearDown();
    }

    #[Test]
    final public function theFirstValueOfAHeaderReplacesWhatTheHostAlreadySent(): void
    {
        $response = $this->request('replace');

        $this->assertSame(['new'], $this->values($response, 'X-Kit-Policy'));
        $this->assertCount(1, $this->values($response, 'Cache-Control'));
    }

    #[Test]
    final public function laterValuesOfTheSameHeaderAreAppended(): void
    {
        $this->assertSame(['one', 'two'], $this->values($this->request('replace'), 'X-Kit-Multi'));
    }

    #[Test]
    final public function setCookieAlwaysAppends(): void
    {
        $cookies = $this->values($this->request('replace'), 'Set-Cookie');

        $this->assertCount(2, $cookies, implode(' | ', $cookies));
        $this->assertStringStartsWith('kit_host=1', $cookies[0]);
        $this->assertStringStartsWith('kit_response=2', $cookies[1]);
    }

    #[Test]
    final public function theStatusCodeIsSent(): void
    {
        $this->assertSame(418, $this->request('replace')['status']);
    }

    #[Test]
    final public function theBodyGoesThroughSendContentAndTheResponseIsNeverCastToAString(): void
    {
        $this->assertSame('plain body', $this->request('body')['body']);
    }

    #[Test]
    final public function aStreamedResponseStreams(): void
    {
        $this->assertSame('alphabetagamma', $this->request('stream')['body']);
    }

    #[Test]
    final public function aBinaryFileResponseStreamsItsFile(): void
    {
        $this->assertSame('file content', $this->request('file')['body']);
    }

    #[Test]
    final public function theEmitterDoesNotEndTheRequest(): void
    {
        $response = $this->request('finish');

        $this->assertSame(['open'], $this->values($response, 'X-Kit-After-Emit'), 'Headers were sent by the emitter: it called flush() or fastcgi_finish_request().');
    }

    #[Test]
    final public function withHeadersAlreadySentTheBodyStillGoesOut(): void
    {
        $response = $this->request('sent');

        $this->assertStringContainsString('host output|', $response['body']);
        $this->assertStringContainsString('late body', $response['body']);
        $this->assertStringNotContainsString('Warning', $response['body']);
    }

    /**
     * Absolute path of the PHP file that prepares the host in the child process.
     */
    abstract protected function hostBootstrapFile(): string;

    /**
     * A PHP expression that evaluates to the host's response emitter.
     */
    abstract protected function emitterExpression(): string;

    /**
     * @return array{status: int, headers: list<string>, body: string}
     */
    private function request(string $scenario): array
    {
        $this->startServer();

        $stream = @fopen('http://127.0.0.1:' . $this->port . '/' . $scenario, 'r', false, stream_context_create([
            'http' => ['ignore_errors' => true, 'timeout' => 10],
        ]));
        $this->assertIsResource($stream, 'The child web server did not answer: ' . @file_get_contents($this->directory . '/server.log'));

        /** @var list<string> $headers */
        $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        $body = (string) stream_get_contents($stream);
        fclose($stream);

        $status = 0;
        if (isset($headers[0]) && 1 === preg_match('~^HTTP/\S+\s+(\d{3})~', $headers[0], $match)) {
            $status = (int) $match[1];
        }

        $position = strpos($body, self::MARKER);
        $this->assertNotFalse($position, 'The child process did not reach the end of the scenario: ' . $body);

        return ['status' => $status, 'headers' => $headers, 'body' => substr($body, 0, $position)];
    }

    /**
     * @param array{status: int, headers: list<string>, body: string} $response
     *
     * @return list<string>
     */
    private function values(array $response, string $name): array
    {
        $values = [];

        foreach ($response['headers'] as $header) {
            if (0 === stripos($header, $name . ':')) {
                $values[] = trim(substr($header, \strlen($name) + 1));
            }
        }

        return $values;
    }

    private function startServer(): void
    {
        $this->assertTrue(\function_exists('proc_open'), 'The emitter kit needs proc_open to start a web server.');

        $this->directory = sys_get_temp_dir() . '/mfw-kit-emitter-' . bin2hex(random_bytes(4));
        mkdir($this->directory, 0o777, true);
        file_put_contents($this->directory . '/router.php', $this->router());
        file_put_contents($this->directory . '/stream.txt', 'file content');

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $process = proc_open(
            [\PHP_BINARY, '-d', 'display_errors=1', '-d', 'xdebug.mode=off', '-S', '127.0.0.1:' . $this->port, $this->directory . '/router.php'],
            [1 => ['file', $this->directory . '/server.log', 'a'], 2 => ['file', $this->directory . '/server.log', 'a']],
            $pipes,
        );
        $this->assertIsResource($process);
        $this->process = $process;

        for ($i = 0; $i < 100; ++$i) {
            $probe = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.1);

            if (false !== $probe) {
                fclose($probe);

                return;
            }

            usleep(50_000);
        }

        $this->fail('The built-in web server did not start: ' . @file_get_contents($this->directory . '/server.log'));
    }

    private function autoloadFile(): string
    {
        foreach (get_included_files() as $file) {
            if (str_ends_with($file, '/vendor/autoload.php')) {
                return $file;
            }
        }

        $this->fail('The Composer autoload file is not among the included files.');
    }

    private function router(): string
    {
        $autoload = var_export($this->autoloadFile(), true);
        $bootstrap = var_export($this->hostBootstrapFile(), true);
        $file = var_export($this->directory . '/stream.txt', true);
        $marker = var_export(self::MARKER, true);
        $expression = $this->emitterExpression();

        return <<<PHP
            <?php
            declare(strict_types=1);

            require {$autoload};
            require {$bootstrap};

            use Symfony\\Component\\HttpFoundation\\BinaryFileResponse;
            use Symfony\\Component\\HttpFoundation\\Cookie;
            use Symfony\\Component\\HttpFoundation\\Response;
            use Symfony\\Component\\HttpFoundation\\StreamedResponse;

            \$scenario = trim((string) parse_url((string) \$_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
            \$emitter = {$expression};

            // Buffer the output: headers_sent() is then true only when the emitter flushed.
            ob_start();

            switch (\$scenario) {
                case 'replace':
                    header('X-Kit-Policy: preset');
                    header('Cache-Control: no-store');
                    header('Set-Cookie: kit_host=1', false);
                    \$response = new Response('replace', 418);
                    \$response->headers->set('X-Kit-Policy', 'new');
                    \$response->headers->set('Cache-Control', 'max-age=0, private');
                    \$response->headers->set('X-Kit-Multi', ['one', 'two']);
                    \$response->headers->setCookie(Cookie::create('kit_response', '2'));
                    break;
                case 'body':
                    \$response = new class('plain body') extends Response {
                        public function __toString(): string
                        {
                            throw new LogicException('The emitter must not cast the response to a string.');
                        }
                    };
                    break;
                case 'stream':
                    \$response = new StreamedResponse(static function (): void {
                        foreach (['alpha', 'beta', 'gamma'] as \$chunk) {
                            echo \$chunk;
                        }
                    });
                    break;
                case 'file':
                    \$response = new BinaryFileResponse({$file});
                    break;
                case 'sent':
                    ob_end_flush();
                    echo 'host output|';
                    flush();
                    ob_start();
                    \$response = new Response('late body');
                    break;
                default:
                    \$response = new Response('finish');
            }

            \$emitter->emit(\$response);

            if (!headers_sent()) {
                header('X-Kit-After-Emit: open');
            }

            echo {$marker};
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            PHP;
    }
}
