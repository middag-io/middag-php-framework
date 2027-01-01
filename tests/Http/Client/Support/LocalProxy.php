<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Client\Support;

/**
 * An HTTP proxy that opens a tunnel to a {@see LocalServer}, whatever the host
 * that it is asked for: it speaks plain HTTP, and the destination speaks TLS.
 *
 * @internal
 */
final readonly class LocalProxy
{
    private ServerProcess $process;

    private string $log;

    public function __construct(LocalServer $destination)
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'mfw-proxy-');
        $port = ServerProcess::freePort();
        $this->process = new ServerProcess([\PHP_BINARY, __DIR__ . '/relay.php', (string) $port, (string) $destination->port(), '', $this->log], $port);
    }

    public function port(): int
    {
        return $this->process->port;
    }

    public function url(string $host = '127.0.0.1'): string
    {
        return 'http://' . $host . ':' . $this->process->port;
    }

    /**
     * @return list<string> one `CONNECT host:port HTTP/1.1` line per tunnel
     */
    public function tunnels(): array
    {
        return file($this->log, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [];
    }

    public function stop(): void
    {
        $this->process->stop();
        @unlink($this->log);
    }
}
