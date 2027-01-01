<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Mail;

use Psr\Log\AbstractLogger;
use Stringable;
use Throwable;

/** Every line of the log, with its fields, as one text. */
final class Lines extends AbstractLogger
{
    /** @var list<string> */
    public array $written = [];

    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->written[] = $message . ' ' . json_encode(array_map(static fn (mixed $value): mixed => $value instanceof Throwable ? $value->getMessage() : $value, $context), JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
