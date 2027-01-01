<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Files;

/** What the disk of the case does wrong now. */
final class Disk
{
    public static bool $stops = false;

    public static bool $changesAByte = false;

    public static bool $takesNoTemporary = false;

    public static bool $hasNoLinks = false;

    /** @param array<string, mixed> $step */
    public static function of(array $step): void
    {
        self::$stops = ($step['dies'] ?? '') === 'content';
        self::$changesAByte = $step['corrupted'] ?? false;
        self::$takesNoTemporary = ($step['lacks'] ?? '') === 'whole';
        self::$hasNoLinks = ($step['lacks'] ?? '') === 'one_step';
    }
}
