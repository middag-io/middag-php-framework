<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Access\App\src;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/** What the case says that is outside of the library: the time, who has which permission, and the contracts. */
final class World implements ClockInterface
{
    /** @return array<string, mixed> */
    public function read(): array
    {
        return json_decode((string) file_get_contents(getenv('CASE_FOLDER') . '/world.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . (1_800_000_000 + $this->read()['at']), new DateTimeZone('UTC'));
    }

    /** The controller of a route was reached. */
    public function ran(): void
    {
        file_put_contents(getenv('CASE_FOLDER') . '/ran', '1');
    }
}
