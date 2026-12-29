<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\VersionSkew;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;

/** @internal */
final class VersionSkewCasesTest extends CaseTestCase
{
    protected static function set(): string
    {
        return 'version-skew';
    }

    protected static function elsewhere(): array
    {
        // Only the browser knows that a file is missing.
        return ['k08' => [2, 3]];
    }

    protected static function known(): array
    {
        return [
            'k09' => new Known(Outcome::NotHere, 'Only the browser knows that something is typed. The server answers 409 to the old page, and accepts its save.'),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): VersionSkewAdapter
    {
        return new VersionSkewAdapter();
    }
}
