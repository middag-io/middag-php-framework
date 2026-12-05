<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Response;

use Middag\Framework\Http\Response\ErrorEnvelope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;
use WeakMap;

/**
 * The debug mark is keyed by the request object and goes with it.
 *
 * @internal
 */
#[CoversClass(ErrorEnvelope::class)]
final class ErrorEnvelopeDebugMarkTest extends TestCase
{
    #[Test]
    public function theMarkBelongsToItsRequestOnly(): void
    {
        $debug = Request::create('/a');
        $other = Request::create('/a');

        ErrorEnvelope::markDebug($debug, true);

        self::assertTrue(ErrorEnvelope::debugEnabled($debug));
        self::assertFalse(ErrorEnvelope::debugEnabled($other));
        self::assertFalse(ErrorEnvelope::debugEnabled(null));
    }

    #[Test]
    public function aDuplicatedRequestDoesNotInheritTheMark(): void
    {
        $request = Request::create('/a');
        ErrorEnvelope::markDebug($request, true);

        self::assertFalse(ErrorEnvelope::debugEnabled($request->duplicate()));
        self::assertSame([], $request->attributes->all());
    }

    #[Test]
    public function markingFalseClearsTheMark(): void
    {
        $request = Request::create('/a');
        ErrorEnvelope::markDebug($request, true);
        ErrorEnvelope::markDebug($request, false);

        self::assertFalse(ErrorEnvelope::debugEnabled($request));
    }

    #[Test]
    public function theEntryGoesWithItsRequest(): void
    {
        $request = Request::create('/a');
        ErrorEnvelope::markDebug($request, true);
        $before = \count($this->marks());

        unset($request);
        gc_collect_cycles();

        self::assertSame($before - 1, \count($this->marks()));
    }

    /**
     * @return WeakMap<Request, true>
     */
    private function marks(): WeakMap
    {
        $value = (new ReflectionProperty(ErrorEnvelope::class, 'debugRequests'))->getValue();
        self::assertInstanceOf(WeakMap::class, $value);

        return $value;
    }
}
