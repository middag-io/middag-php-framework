<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Signal\App\src;

use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use RuntimeException;
use Throwable;

final class Reporter implements ErrorReporterInterface
{
    public function report(Throwable $throwable, array $context = []): void
    {
        if (Application::$reports === 'down') {
            throw new RuntimeException('The tool does not answer.');
        }

        Application::$reported[] = $context['error'] ?? [];
    }
}
