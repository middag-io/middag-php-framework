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
 * The answer of an erasure in every place. Each place is in one of the two
 * lists, by its name.
 *
 * @api
 */
final readonly class ErasureResult
{
    /**
     * @param array<string, PlaceErasure> $places name of the place => what happened there
     * @param list<string>                $failed the places that failed, where part of the data may be gone and part may be left
     */
    public function __construct(
        public array $places,
        public array $failed,
    ) {}

    /**
     * Whether every place did its part. When one failed, call the erasure again:
     * the places that are done answer that there is nothing to erase.
     */
    public function isComplete(): bool
    {
        return $this->failed === [];
    }
}
