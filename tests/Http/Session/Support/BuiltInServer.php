<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session\Support;

use PHPUnit\Framework\Assert;

/**
 * PHP's built-in web server (the `cli-server` SAPI) for a test: a real HTTP
 * round trip, so the cookie flags and the headers are the ones a client sees.
 *
 * `start()` returns false when `proc_open` is unavailable, so the test can skip
 * on that alone. `stop()` kills the process, also after a failure.
 *
 * @internal
 */
final class BuiltInServer
{
    /** @var null|resource */
    private $process;

    private string $dir = '';

    private int $port = 0;

    /**
     * @param list<string> $iniArguments `-d key=value` pairs, as `key=value`
     * @param null|string  $router       router script; the default one when null
     */
    public function start(array $iniArguments = [], ?string $router = null): bool
    {
        if (!\function_exists('proc_open')) {
            return false;
        }

        $this->dir = sys_get_temp_dir() . '/mfw-session-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/sessions', 0o777, true);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        Assert::assertNotFalse($socket);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        Assert::assertIsString($name);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $command = [\PHP_BINARY, '-d', 'session.save_path=' . $this->dir . '/sessions'];

        foreach ($iniArguments as $argument) {
            $command[] = '-d';
            $command[] = $argument;
        }
        $command[] = '-S';
        $command[] = '127.0.0.1:' . $this->port;
        $command[] = $router ?? __DIR__ . '/session_router.php';

        $process = proc_open(
            $command,
            [1 => ['file', $this->dir . '/server.log', 'a'], 2 => ['file', $this->dir . '/server.log', 'a']],
            $pipes,
        );
        Assert::assertIsResource($process);
        $this->process = $process;

        for ($i = 0; $i < 100; ++$i) {
            $probe = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.1);

            if (false !== $probe) {
                fclose($probe);

                return true;
            }

            usleep(50_000);
        }

        Assert::fail('The built-in web server did not start: ' . @file_get_contents($this->dir . '/server.log'));
    }

    public function stop(): void
    {
        if (\is_resource($this->process)) {
            proc_terminate($this->process, 9);
            proc_close($this->process);
            $this->process = null;
        }

        foreach (glob($this->dir . '/sessions/*') ?: [] as $file) {
            @unlink($file);
        }

        foreach (glob($this->dir . '/*.*') ?: [] as $file) {
            @unlink($file);
        }

        if ('' !== $this->dir) {
            @rmdir($this->dir . '/sessions');
            @rmdir($this->dir);
        }
    }

    /**
     * @param list<string> $headers request headers, as `Name: value`
     *
     * @return array{headers: list<string>, body: string}
     */
    public function get(string $path, array $headers = []): array
    {
        $context = stream_context_create(['http' => [
            'header' => implode("\r\n", $headers),
            'ignore_errors' => true,
        ]]);

        // Read headers from the stream metadata: http_get_last_response_headers()
        // only exists from PHP 8.4 and the library supports 8.3.
        $stream = fopen('http://127.0.0.1:' . $this->port . $path, 'r', false, $context);
        Assert::assertIsResource($stream, (string) @file_get_contents($this->dir . '/server.log'));

        /** @var list<string> $responseHeaders */
        $responseHeaders = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        $body = stream_get_contents($stream);
        fclose($stream);
        Assert::assertIsString($body);

        return ['headers' => $responseHeaders, 'body' => $body];
    }

    /**
     * The names of the records that PHP keeps, without the `sess_` prefix.
     *
     * @return list<string>
     */
    public function records(): array
    {
        return array_map(static fn (string $file): string => substr(basename($file), 5), glob($this->dir . '/sessions/sess_*') ?: []);
    }

    /**
     * The `Set-Cookie` line of the session cookie.
     *
     * @param array{headers: list<string>, body: string} $response
     */
    public static function sessionCookie(array $response): string
    {
        foreach ($response['headers'] as $header) {
            if (0 === stripos($header, 'Set-Cookie: PHPSESSID=')) {
                return $header;
            }
        }

        Assert::fail('No session cookie in: ' . implode(' | ', $response['headers']) . ' body: ' . $response['body']);
    }

    /**
     * @param array{headers: list<string>, body: string} $response
     *
     * @return list<string> the values of every header of that name
     */
    public static function headerValues(array $response, string $name): array
    {
        $values = [];

        foreach ($response['headers'] as $header) {
            if (0 === stripos($header, $name . ':')) {
                $values[] = trim(substr($header, \strlen($name) + 1));
            }
        }

        return $values;
    }
}
