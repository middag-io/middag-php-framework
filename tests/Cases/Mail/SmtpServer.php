<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Mail;

use LogicException;

/** The process of smtp-server.php, which ends with this object. */
final class SmtpServer
{
    public readonly string $dsn;

    /** @var resource */
    private $process;

    /** @var array<int, resource> */
    private array $pipes = [];

    public function __construct(private readonly string $file, string $mode = '')
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/smtp-server.php', $file, $mode], [1 => ['pipe', 'w']], $this->pipes);

        if ($process === false) {
            throw new LogicException('The mail server of the test did not start.');
        }
        $this->process = $process;
        $this->dsn = 'smtp://127.0.0.1:' . trim((string) fgets($this->pipes[1])) . '?auto_tls=false';
    }

    public function __destruct()
    {
        proc_terminate($this->process, 9);
        proc_close($this->process);
    }

    /** @return list<array{to: list<string>, data: string}> what it took since the last time */
    public function taken(): array
    {
        $lines = is_file($this->file) ? file($this->file, FILE_IGNORE_NEW_LINES) : [];
        file_put_contents($this->file, '');

        return array_map(static fn (string $line): array => json_decode($line, true), $lines ?: []);
    }
}
