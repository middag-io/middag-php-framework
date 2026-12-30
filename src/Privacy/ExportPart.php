<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Privacy;

/**
 * One part of the export of a place.
 *
 * @api
 */
final readonly class ExportPart
{
    /**
     * @param list<array<string, mixed>> $items
     * @param null|string                $next  what to ask the next part with, or null when this is the last one
     */
    public function __construct(
        public array $items,
        public ?string $next = null,
    ) {}
}
