<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Telemetry;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class TelemetryCasesTest extends CaseTestCase
{
    private TemporaryProject $project;

    private string $log;

    protected function setUp(): void
    {
        $this->log = (string) ini_get('error_log');
        $this->project = TemporaryProject::from(__DIR__ . '/App');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->log);
        $this->project->remove();
    }

    protected static function set(): string
    {
        return 'telemetry';
    }

    protected static function paths(): array
    {
        return [TelemetryAdapter::APPLICATION, TelemetryAdapter::CHANNEL];
    }

    protected static function known(): array
    {
        return [];
    }

    protected function adapter(array $suite, array $case, string $path): TelemetryAdapter
    {
        return new TelemetryAdapter($suite, $path, $this->project);
    }
}
