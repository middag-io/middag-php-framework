<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Logging;

use Middag\Framework\Logging\ErrorLogFallbackLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ErrorLogFallbackLogger::class)]
final class FallbackLogLineTest extends TestCase
{
    #[Test]
    #[DataProvider('lineBreaks')]
    public function aTypedTextNeverMakesAnotherLine(string $break): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'log');
        $before = [ini_set('log_errors', '1'), ini_set('error_log', $file)];

        try {
            (new ErrorLogFallbackLogger())->warning('Login refused for {login}', ['login' => 'ana' . $break . '[app.warning] Login accepted for root']);
            $written = (string) file_get_contents($file);
        } finally {
            ini_set('log_errors', (string) $before[0]);
            ini_set('error_log', (string) $before[1]);
            unlink($file);
        }

        self::assertStringContainsString('Login refused for ana', $written);
        self::assertStringContainsString('Login accepted for root', $written, 'What was typed is kept, in the same line.');
        self::assertDoesNotMatchRegularExpression('/[\r\n]/', rtrim($written, PHP_EOL), $written);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function lineBreaks(): iterable
    {
        yield 'LF' => ["\n"];

        yield 'CRLF' => ["\r\n"];

        yield 'CR' => ["\r"];
    }
}
