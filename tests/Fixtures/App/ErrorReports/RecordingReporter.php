<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\App\ErrorReports;

use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use RuntimeException;
use Throwable;

/**
 * Keeps what it is told, and can fail.
 *
 * @internal
 */
final class RecordingReporter implements ErrorReporterInterface
{
    /** @var list<array{string, string, array<string, mixed>}> the class, the message and the context */
    public static array $reports = [];

    public static bool $fails = false;

    public function report(Throwable $throwable, array $context = []): void
    {
        self::$reports[] = [$throwable::class, $throwable->getMessage(), $context];

        if (self::$fails) {
            throw new RuntimeException('the tool is out');
        }
    }
}
