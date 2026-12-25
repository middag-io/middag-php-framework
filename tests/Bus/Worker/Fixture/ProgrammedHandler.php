<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Worker\Fixture;

use Closure;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Counts its calls and does what the test says.
 *
 * @internal
 */
#[AsMessageHandler]
final class ProgrammedHandler
{
    public static int $calls = 0;

    /** @var null|Closure(): void */
    public static ?Closure $program = null;

    public function __invoke(RecordCommand $command): void
    {
        ++self::$calls;

        if (self::$program instanceof Closure) {
            (self::$program)();
        }
    }

    public static function reset(): void
    {
        self::$calls = 0;
        self::$program = null;
    }
}
