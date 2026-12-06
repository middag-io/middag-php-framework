<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\ComposedApp\Module;

use Middag\Framework\Observability\Contract\ProfileCollectorInterface;

/**
 * A collector that keeps the labels it records, across instances.
 *
 * @internal
 */
final class RecordingProfileCollector implements ProfileCollectorInterface
{
    /** @var list<string> */
    public static array $labels = [];

    public function record(string $category, string $label, array $context = [], ?float $durationMs = null): void
    {
        self::$labels[] = $category . ':' . $label;
    }

    public function events(): array
    {
        return [];
    }

    public function reset(): void {}
}
