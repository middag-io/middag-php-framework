<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Language;

use Psr\Log\AbstractLogger;
use Stringable;

/** Keeps the texts that the log said that are missing, such as `pt-BR undo`. */
final class Told extends AbstractLogger
{
    /** @var list<string> */
    public array $texts = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        if (isset($context['key'], $context['locale'])) {
            $this->texts[] = str_replace('_', '-', $context['locale']) . ' ' . $context['key'];
        }
    }
}
