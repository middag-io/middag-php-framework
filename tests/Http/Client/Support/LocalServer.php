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

/**
 * A server on 127.0.0.1 for the HTTP client tests, over TLS: PHP's built-in
 * server, which speaks plain HTTP, behind a relay that holds a certificate. A
 * client of the test trusts it with {@see TestCertificate::trusted()}. Every
 * request is written to a log, so a test can prove that a refused destination
 * was never connected to.
 *
 * @internal
 */
final class LocalServer
{
    private ?ServerProcess $php = null;

    private ?ServerProcess $tls = null;

    private string $log = '';

    public function start(): bool
    {
        if (!\function_exists('proc_open') || !\extension_loaded('openssl')) {
            return false;
        }

        $this->log = (string) tempnam(sys_get_temp_dir(), 'mfw-http-client-');
        $plain = ServerProcess::freePort();
        $this->php = new ServerProcess([\PHP_BINARY, '-S', '127.0.0.1:' . $plain, __DIR__ . '/router.php'], $plain, ['MFW_LOG' => $this->log]);
        $this->tls = ServerProcess::tlsInFrontOf($plain);

        return true;
    }

    public function stop(): void
    {
        $this->tls?->stop();
        $this->php?->stop();

        if ('' !== $this->log) {
            @unlink($this->log);
        }

        foreach (glob(sys_get_temp_dir() . '/mfw-flaky-*') ?: [] as $file) {
            @unlink($file);
        }
    }

    public function port(): int
    {
        return $this->tls->port ?? 0;
    }

    public function url(string $path = '/ok', string $host = '127.0.0.1'): string
    {
        return 'https://' . $host . ':' . $this->port() . $path;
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
