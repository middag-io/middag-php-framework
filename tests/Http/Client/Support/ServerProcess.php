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

use PHPUnit\Framework\Assert;

/**
 * One server of the tests in a process of its own, on a port of the loopback.
 *
 * @internal
 */
final class ServerProcess
{
    /** @var null|resource */
    private $process;

    /**
     * @param list<string>          $command
     * @param array<string, string> $env     added to the environment
     */
    public function __construct(array $command, public readonly int $port, array $env = [])
    {
        $process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env + getenv());
        Assert::assertIsResource($process);
        $this->process = $process;

        for ($i = 0; $i < 200; ++$i) {
            $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);

            if (false !== $probe) {
                fclose($probe);

                return;
            }

            usleep(50_000);
        }

        Assert::fail('The server of the test did not start.');
    }

    /**
     * A relay that answers in TLS, with the {@see TestCertificate}, in front of
     * a server that speaks plain text on `$port`.
     */
    public static function tlsInFrontOf(int $port): self
    {
        $front = self::freePort();

        return new self([\PHP_BINARY, __DIR__ . '/relay.php', (string) $front, (string) $port, TestCertificate::file(), ''], $front);
    }

    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        Assert::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    public function stop(): void
    {
        if (\is_resource($this->process)) {
            proc_terminate($this->process, 9);
            proc_close($this->process);
            $this->process = null;
        }
    }
}
