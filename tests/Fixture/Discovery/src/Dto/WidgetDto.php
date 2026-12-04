<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\Discovery\src\Dto;

/**
 * Discovery fixture: under a `Dto` directory, so the default exclude skips
 * it; its scalar constructor would fail the compile otherwise.
 *
 * @internal
 */
final readonly class WidgetDto
{
    public function __construct(public string $name) {}
}
