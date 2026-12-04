<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Client\Support;

use PHPUnit\Framework\Assert;

/**
 * PHP's built-in web server on loopback for the HTTP client tests: a real
 * network round trip, with a request log a test reads to prove what reached the
 * server and what did not.
 *
 * @internal
 */
final class LocalServer
{
    /** @var null|resource */
    private $process;

    private string $log = '';

    private int $port = 0;

    public function start(): bool
    {
        if (!\function_exists('proc_open')) {
            return false;
        }

        $this->log = sys_get_temp_dir() . '/mfw-http-client-' . bin2hex(random_bytes(4)) . '.log';
        touch($this->log);
        putenv('MFW_LOG=' . $this->log);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        Assert::assertNotFalse($socket);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        Assert::assertIsString($name);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $process = proc_open(
            [\PHP_BINARY, '-S', '127.0.0.1:' . $this->port, __DIR__ . '/router.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        putenv('MFW_LOG');
        Assert::assertIsResource($process);
        $this->process = $process;

        for ($i = 0; $i < 100; ++$i) {
            $probe = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.1);

            if (false !== $probe) {
                fclose($probe);

                // The probe itself is a request-less connection: nothing is logged for it.
                return true;
            }

            usleep(50_000);
        }

        Assert::fail('The built-in web server did not start.');
    }

    public function stop(): void
    {
        if (\is_resource($this->process)) {
            proc_terminate($this->process, 9);
            proc_close($this->process);
            $this->process = null;
        }

        if ('' !== $this->log) {
            @unlink($this->log);
        }

        foreach (glob(sys_get_temp_dir() . '/mfw-flaky-*') ?: [] as $file) {
            @unlink($file);
        }
    }

    public function port(): int
    {
        return $this->port;
    }

    public function url(string $path = '/ok', string $host = '127.0.0.1'): string
    {
        return 'http://' . $host . ':' . $this->port . $path;
    }

    /**
     * @return list<string> one `METHOD /path host=...` line per request that reached the server
     */
    public function requests(): array
    {
        $lines = file($this->log, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);

        return false === $lines ? [] : $lines;
    }
}
