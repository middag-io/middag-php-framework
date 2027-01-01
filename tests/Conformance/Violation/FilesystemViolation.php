<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Filesystem\Conformance\FilesystemConformanceTestCase;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A host filesystem that does not confine a path to its root and
 * writes over a file that is there, and whose open file is not held.
 *
 * @internal
 */
final class FilesystemViolation extends FilesystemConformanceTestCase implements ViolatesTheKit
{
    private ?string $base = null;

    protected function tearDown(): void
    {
        if (null !== $this->base) {
            (new Filesystem())->remove($this->base);
        }
    }

    public static function brokenClauses(): array
    {
        return [
            'aPathThatClimbsOutOfTheRootIsRefusedAndNothingIsWritten',
            'aTakenPathIsRefusedUnlessTheCallAsksToReplace',
            'anAcceptedRiskDoesNotWriteOverATakenPath',
            'contentsWithAnotherDigestAreRefusedAndNothingIsWritten',
            'openingAMissingFileThrowsAtTheCall',
            'anOpenFileGivesItsSizeAndItsContentInPieces',
            'aRangeOfAnOpenFileIsReadAlone',
            'twoReadingsOfAnOpenFileDoNotMix',
            'anOpenFileIsTheVersionThatWasOpened',
            'aClosedFileRefusesToReadAndClosesAgain',
        ];
    }

    protected function createFilesystem(): FilesystemInterface
    {
        $this->base ??= sys_get_temp_dir() . '/mfw-kit-fs-bad-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->base . '/root');

        return new UnconfinedFilesystem($this->base . '/root');
    }
}
