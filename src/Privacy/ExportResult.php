<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Privacy;

/**
 * The answer of an export in every place. Each place is in one of the two
 * lists, by its name.
 *
 * @api
 */
final readonly class ExportResult
{
    /**
     * @param array<string, int> $exported name of the place => how many items it gave
     * @param list<string>       $failed   the places that failed; the items that one gave before it failed were already delivered
     */
    public function __construct(
        public array $exported,
        public array $failed,
    ) {}

    /**
     * Whether every place gave all that it has.
     */
    public function isComplete(): bool
    {
        return $this->failed === [];
    }
}
