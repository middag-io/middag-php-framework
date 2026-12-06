<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\ConfiguredApp\src;

use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The project's logger: keeps the messages it receives.
 *
 * @internal
 */
#[Exclude]
final class RecordingLogger extends AbstractLogger
{
    /** @var list<string> */
    public static array $messages = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        self::$messages[] = (string) $message;
    }
}
