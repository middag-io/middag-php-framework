<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Http\Conformance\ResponseEmitterConformanceTestCase;
use Middag\Framework\Tests\Conformance\Fixture\HostStyleResponseEmitter;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The emitter kit run against a reference host emitter. The framework's own
 * `SapiResponseEmitter` calls `Response::send()`, which is the standalone
 * behaviour and not the host one, so it is the wrong fixture of
 * {@see KitDetectsViolationsTest}.
 *
 * @internal
 */
#[CoversNothing]
final class ResponseEmitterDefaultsTest extends ResponseEmitterConformanceTestCase
{
    protected function hostBootstrapFile(): string
    {
        return __DIR__ . '/Fixture/host_bootstrap.php';
    }

    protected function emitterExpression(): string
    {
        return 'new \\' . HostStyleResponseEmitter::class . '()';
    }
}
