<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Http\Routing\Conformance\RouterSignatureConformanceTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * A host router whose `generateUrl()` returns an empty string for an unknown route.
 *
 * @internal
 */
#[CoversNothing]
final class RouterSignatureViolation extends RouterSignatureConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return ['anUnknownRouteThrowsAndIsNeverAnEmptyString'];
    }

    protected function createRouter(): UrlGeneratorInterface
    {
        return new EmptyUrlRouter();
    }
}
