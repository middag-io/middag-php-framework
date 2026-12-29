<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Log;

use IteratorAggregate;
use JsonSerializable;
use RuntimeException;
use Traversable;

/** Fails in the two ways that a writer reads an object. */
final class BreaksWhenRead implements IteratorAggregate, JsonSerializable
{
    public function getIterator(): Traversable
    {
        throw new RuntimeException('cannot be read');
    }

    public function jsonSerialize(): mixed
    {
        throw new RuntimeException('cannot be read');
    }
}
