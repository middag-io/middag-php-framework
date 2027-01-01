<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\InternalEvents\App\src;

use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class LaterHandler
{
    /** @var list<string> */
    public static array $done = [];

    /** @var list<string> */
    public static array $failed = [];

    public function __invoke(Later $work): void
    {
        if ($work->fails) {
            self::$failed[] = $work->listener;

            throw new RuntimeException("{$work->listener} failed");
        }

        self::$done[] = $work->listener;
    }
}
