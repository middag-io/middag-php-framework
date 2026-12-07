<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SECURITY.md promises that the `composer audit` job fails on any advisory
 * against the locked set. The job resolves the lock first, because
 * `composer.lock` is not committed, audits the locked set, and is a need of
 * the required check, so a red audit blocks a merge.
 *
 * @internal
 */
#[CoversNothing]
final class CiWorkflowTest extends TestCase
{
    #[Test]
    public function theAuditJobResolvesTheLockThenAuditsTheLockedSet(): void
    {
        $job = $this->job('composer-audit');
        $resolve = strpos($job, 'composer update --no-install');
        $audit = strpos($job, 'composer audit --locked');

        self::assertNotFalse($resolve, 'the job does not resolve the lock');
        self::assertNotFalse($audit, 'the job does not audit the locked set');
        self::assertLessThan($audit, $resolve, 'the lock is resolved after the audit');
        self::assertStringNotContainsString('continue-on-error', $job);
    }

    #[Test]
    public function theRequiredCheckNeedsTheAuditJob(): void
    {
        self::assertMatchesRegularExpression('/^\s+needs:\s*\[[^\]]*\bcomposer-audit\b[^\]]*\]/m', $this->job('ci-required'));
    }

    #[Test]
    public function theLockIsNotCommitted(): void
    {
        $ignored = (string) file_get_contents(\dirname(__DIR__, 2) . '/.gitignore');

        self::assertMatchesRegularExpression('/^\/?composer\.lock$/m', $ignored, 'with a committed lock the resolve step would hide it');
    }

    private function job(string $id): string
    {
        $workflow = (string) file_get_contents(\dirname(__DIR__, 2) . '/.github/workflows/ci.yml');
        $start = strpos($workflow, "\n  " . $id . ":\n");
        self::assertNotFalse($start, 'ci.yml has no job ' . $id);

        $next = preg_match('/\n  [a-z0-9-]+:\n/', $workflow, $match, PREG_OFFSET_CAPTURE, $start + 1);

        return substr($workflow, $start, 1 === $next ? $match[0][1] - $start : null);
    }
}
