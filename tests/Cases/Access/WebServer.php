<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Access;

use LogicException;

/**
 * The web server of PHP over one script, on a free port. With no host, the
 * library opens a session only in a web server.
 */
final class WebServer
{
    /** @var resource */
    private $process;

    private readonly string $address;

    /**
     * @param string                $script      what answers every request
     * @param string                $folder      where the server keeps its log and the sessions
     * @param array<string, string> $environment
     */
    public function __construct(string $script, private readonly string $folder, array $environment)
    {
        $free = stream_socket_server('tcp://127.0.0.1:0') ?: throw new LogicException('No free port.');
        $this->address = (string) stream_socket_get_name($free, false);
        fclose($free);
        @mkdir($folder . '/sessions');
        $log = ['file', $folder . '/server.log', 'a'];
        $this->process = proc_open(
            [PHP_BINARY, '-d', "session.save_path={$folder}/sessions", '-d', 'display_errors=0', '-d', 'log_errors=1', '-S', $this->address, $script],
            [['file', '/dev/null', 'r'], $log, $log],
            $pipes,
            $folder,
            $environment + array_diff_key(getenv(), ['APP_ENV' => 1, 'MIDDAG_ENV' => 1]),
        ) ?: throw new LogicException('The server did not start.');

        for ($attempt = 0; $attempt < 200; ++$attempt) {
            $connection = @stream_socket_client("tcp://{$this->address}", timeout: 1);

            if ($connection !== false) {
                fclose($connection);

                return;
            }

            usleep(20_000);
        }

        throw new LogicException('The server did not answer: ' . file_get_contents($folder . '/server.log'));
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{status: int, headers: array<string, list<string>>, body: string}
     */
    public function request(string $method, string $target, array $headers = [], string $body = ''): array
    {
        $answered = [];
        $curl = curl_init("http://{$this->address}{$target}");
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PATH_AS_IS => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => array_map(static fn (string $name, string $value): string => "{$name}: {$value}", array_keys($headers), array_values($headers)),
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$answered): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $answered[strtolower($name)][] = trim($value);
                }

                return strlen($line);
            },
        ] + ($body === '' ? [] : [CURLOPT_POSTFIELDS => $body]));
        $content = curl_exec($curl);

        if (!is_string($content)) {
            throw new LogicException(curl_error($curl) . ': ' . file_get_contents($this->folder . '/server.log'));
        }

        return ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'headers' => $answered, 'body' => $content];
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }
}
