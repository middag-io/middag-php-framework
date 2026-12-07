<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture\UserContext;

/**
 * One item of a batch; `$userId` is the user that sent it, for the explicit-stamp case.
 */
final readonly class BatchItem
{
    public function __construct(
        public int|string|null $userId,
        public bool $stampEachItem = false,
    ) {}
}
