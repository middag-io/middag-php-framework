<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Console;

use LogicException;
use Middag\Framework\Tests\Cases\Applications;

/**
 * Runs each command in a process of its own, with the console of a standalone
 * application, and reads the exit code and the two outputs.
 */
final readonly class ConsoleAdapter
{
    private string $orders;

    /** @param array<string, mixed> $suite */
    public function __construct(array $suite, private string $folder)
    {
        $this->orders = $folder . '/orders.json';
        file_put_contents($this->orders, json_encode($suite['orders'], JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function run(array $step): array
    {
        $before = $this->left();
        $environment = ['CASE_ORDERS' => $this->orders, 'CASE_DOWN' => $step['down'][0] ?? '', 'CASE_DEFAULT' => $step['default'] ?? '', 'COLUMNS' => '200']
            + (($step['terminal'] ?? false) ? ['CASE_ANSWER' => $step['answer'] . "\n"] : []);
        $process = proc_open(
            [PHP_BINARY, Applications::process('console', __DIR__ . '/console.php'), $this->folder, ...$step['args']],
            [['file', '/dev/null', 'r'], ['file', "{$this->folder}/out", 'w'], ['file', "{$this->folder}/err", 'w']],
            $pipes,
            null,
            $environment + array_diff_key(getenv(), ['APP_ENV' => 1, 'MIDDAG_ENV' => 1]),
        ) ?: throw new LogicException('The process did not start.');
        $code = proc_close($process);
        $out = trim((string) file_get_contents("{$this->folder}/out"));
        $err = trim((string) file_get_contents("{$this->folder}/err"));

        return [
            'code' => $code,
            'out' => $out,
            'err' => $this->told($err),
            'erased' => $before - $this->left(),
            'asked' => preg_match('/erase .+\?/', $out, $match) === 1 ? $match[0] : null,
            'shows' => isset($step['look_for']) && str_contains($out . $err, $step['look_for']),
        ];
    }

    private function left(): int
    {
        return array_sum(json_decode((string) file_get_contents($this->orders), true, 512, JSON_THROW_ON_ERROR));
    }

    /** What the console told, in the words of the cases. What is not known stays as it is. */
    private function told(string $error): string
    {
        return match (1) {
            preg_match('/Command "([^"]+)" is not defined\./', $error, $match) => "unknown command: {$match[1]}",
            preg_match('/The "([^"]+)" option does not exist\./', $error, $match) => "unknown option: {$match[1]}",
            preg_match('/Not enough arguments \(missing: "([^"]+)"\)\./', $error, $match) => "missing: {$match[1]}",
            preg_match('/^Nobody can answer here, .*: (confirm with --\S+)\.$/', $error, $match) => $match[1],
            default => $error,
        };
    }
}
