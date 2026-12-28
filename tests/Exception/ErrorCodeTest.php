<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Exception;

use Generator;
use Middag\Framework\Exception\ErrorCode;
use Middag\Framework\Exception\MiddagCsrfTokenMismatchException;
use Middag\Framework\Exception\MiddagException;
use Middag\Framework\Exception\MiddagNotFoundException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The one code table of FW-010.
 *
 * @internal
 */
#[CoversClass(ErrorCode::class)]
final class ErrorCodeTest extends TestCase
{
    #[Test]
    #[DataProvider('statusRows')]
    public function eachStatusHasItsRow(int $status, string $code): void
    {
        self::assertSame($code, ErrorCode::resolve($status));
    }

    /**
     * @return Generator<string, array{int, string}>
     */
    public static function statusRows(): Generator
    {
        yield '500' => [500, 'server_error'];

        yield '503' => [503, 'server_error'];

        yield '404' => [404, 'not_found'];

        yield '405' => [405, 'method_not_allowed'];

        yield '401' => [401, 'unauthorized'];

        yield '403' => [403, 'forbidden'];

        yield '422' => [422, 'validation_failed'];

        yield '400' => [400, 'http_error'];

        yield '410' => [410, 'http_error'];

        yield '409' => [409, 'conflict'];

        yield '429' => [429, 'rate_limited'];
    }

    #[Test]
    public function aFiveHundredIsAlwaysServerErrorWhateverTheDeclaredCode(): void
    {
        self::assertSame('server_error', ErrorCode::resolve(500, 'database_down'));
        self::assertSame('server_error', ErrorCode::resolve(502, 'csrf_token_mismatch'));
    }

    #[Test]
    public function aWellFormedCodeDeclaredOnAFourHundredWins(): void
    {
        self::assertSame('order_already_paid', ErrorCode::resolve(409, 'order_already_paid'));
        self::assertSame('csrf_token_mismatch', ErrorCode::resolve(403, (new MiddagCsrfTokenMismatchException())->getErrorCode()));
    }

    #[Test]
    #[DataProvider('malformedCodes')]
    public function aMalformedDeclaredCodeFallsBackToTheStatusRow(string $declared): void
    {
        self::assertSame('forbidden', ErrorCode::resolve(403, $declared));
    }

    /**
     * @return Generator<string, array{string}>
     */
    public static function malformedCodes(): Generator
    {
        yield 'empty' => [''];

        yield 'upper case' => ['Forbidden'];

        yield 'leading digit' => ['1_code'];

        yield 'space' => ['bad code'];

        yield 'trailing newline' => ["bad\n"];

        yield 'markup' => ['<b>x</b>'];
    }

    #[Test]
    public function theCsrfCodeLivesInTheTable(): void
    {
        self::assertSame(ErrorCode::CSRF_TOKEN_MISMATCH, MiddagCsrfTokenMismatchException::ERROR_CODE);
    }

    #[Test]
    public function problemType(): void
    {
        self::assertSame('urn:middag:error:not_found', ErrorCode::problemType(ErrorCode::resolve((new MiddagNotFoundException())->getStatusCode())));
        self::assertSame('urn:middag:error:csrf_token_mismatch', ErrorCode::problemType(ErrorCode::resolve(403, 'csrf_token_mismatch')));
        self::assertSame(
            ErrorCode::problemType(ErrorCode::resolve(500)),
            ErrorCode::problemType(ErrorCode::resolve((new class('x') extends MiddagException {})->getStatusCode(), 'declared_on_a_5xx')),
            'a 5xx class never gets a type of its own',
        );
    }
}
