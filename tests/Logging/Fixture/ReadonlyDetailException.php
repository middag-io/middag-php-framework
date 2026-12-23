<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Logging\Fixture;

use LogicException;
use Throwable;

/**
 * An exception with a constructor and a readonly property of its own.
 *
 * @internal
 */
final class ReadonlyDetailException extends LogicException
{
    public function __construct(public readonly string $detail, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 42, $previous);
    }
}
