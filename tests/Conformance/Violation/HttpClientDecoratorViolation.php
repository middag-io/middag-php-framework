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

use Closure;
use Middag\Framework\Http\Client\Conformance\HttpClientDecoratorConformanceTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * A host "guard" that is no decorator at all: nothing is checked.
 *
 * @internal
 */
#[CoversNothing]
final class HttpClientDecoratorViolation extends HttpClientDecoratorConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return ['aBlockedLiteralAddressThrowsAndTheInnerClientIsNeverCalled'];
    }

    protected function createDecoratedClient(HttpClientInterface $inner, Closure $resolve): HttpClientInterface
    {
        return $inner;
    }
}
