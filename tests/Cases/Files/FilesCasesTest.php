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

// Here, and not in the adapter: PHP chooses the function in the first call.
require_once __DIR__ . '/store-faults.php';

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
            'f23' => new Known(Outcome::Missing, 'A download is the default, and SVG and XML never open. A module can open only a PNG, a JPEG, a GIF or a WebP, and a PDF is always a download. The `news.rss` of step 9 is read as plain text, and refused.'),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): FilesAdapter
    {
        return new FilesAdapter($suite, $this->project->directory);
    }
}
