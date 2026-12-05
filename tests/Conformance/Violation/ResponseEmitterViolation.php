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

use Middag\Framework\Http\Conformance\ResponseEmitterConformanceTestCase;
use Middag\Framework\Http\SapiResponseEmitter;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The standalone emitter used as a host emitter: `Response::send()` appends
 * every header to what the host sent and ends the request.
 *
 * @internal
 */
#[CoversNothing]
final class ResponseEmitterViolation extends ResponseEmitterConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return ['theFirstValueOfAHeaderReplacesWhatTheHostAlreadySent', 'theEmitterDoesNotEndTheRequest'];
    }

    protected function hostBootstrapFile(): string
    {
        return __DIR__ . '/../Fixture/host_bootstrap.php';
    }

    protected function emitterExpression(): string
    {
        return 'new \\' . SapiResponseEmitter::class . '()';
    }
}
