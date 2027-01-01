<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\VersionSkew;

use Middag\Framework\Tests\Cases\CaseTestCase;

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
        return [];
    }

    protected function adapter(array $suite, array $case, string $path): VersionSkewAdapter
    {
        return new VersionSkewAdapter();
    }
}
