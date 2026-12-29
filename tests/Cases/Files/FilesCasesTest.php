<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Files;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class FilesCasesTest extends CaseTestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::from(__DIR__ . '/App');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    protected static function set(): string
    {
        return 'files';
    }

    protected static function known(): array
    {
        return [
            'f02' => new Known(Outcome::Fails, 'The file that was cut is never read as one. The temporary file of the write stays beside it when the process ends there, and a write in the same folder takes it away after a day.', [3 => ['temporary']]),
            'f23' => new Known(Outcome::Missing, 'A download is the default, and SVG and XML never open. A module can open a PNG, a JPEG, a GIF, a WebP and a PDF. The `news.rss` of step 9 is read as plain text, and refused, so step 10 has nothing to open.', [9 => ['stored'], 10 => ['disposition']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): FilesAdapter
    {
        return new FilesAdapter($suite, $this->project->directory);
    }
}
