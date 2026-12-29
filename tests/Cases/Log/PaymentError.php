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

use RuntimeException;
use Throwable;

final class PaymentError extends RuntimeException
{
    public function __construct(string $message, string $code, Throwable $previous)
    {
        parent::__construct($message, 0, $previous);
        // A code that is a text, as the one of PDOException.
        $this->code = $code;
    }
}
