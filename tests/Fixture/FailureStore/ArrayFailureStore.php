<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\FailureStore;

use Symfony\Component\Messenger\Envelope;

/**
 * The rows of a failure table, shared by every transport built over it, so a
 * new transport sees what another one wrote, as a second process would.
 *
 * @internal
 */
final class ArrayFailureStore
{
    /** @var array<int, Envelope> */
    public array $rows = [];

    public int $nextId = 1;
}
