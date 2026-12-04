<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Security;

use Closure;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Tests\Http\Fixture\AccessReview\StaticChild;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use Middag\Framework\Tests\Http\Support\StubCapabilityChecker;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A static action inherited by a subclass is read through the subclass, whether
 * the route holds it as `[Class, 'method']`, as a first-class callable or as
 * `Closure::fromCallable()`: the three forms of one action get one answer, from
 * the reader and through the real kernel.
 *
 * @internal
 */
#[CoversClass(AccessRequirementReader::class)]
final class StaticCallableAccessTest extends TestCase
{
    /**
     * @param Closure(): mixed $handler
     */
    #[Test]
    #[DataProvider('forms')]
    public function everyFormReadsAsTheArrayForm(string $action, Closure $handler): void
    {
        $reader = new AccessRequirementReader();

        $expected = $reader->forCallable([StaticChild::class, $action]);
        $actual = $reader->forCallable($handler());

        self::assertSame($expected->source, $actual->source);
        self::assertSame($expected->login, $actual->login);
        self::assertSame($expected->capabilityKeys(), $actual->capabilityKeys());
    }

    #[Test]
    public function theSubclassProtectionIsKeptForAnInheritedStaticAction(): void
    {
        $requirements = (new AccessRequirementReader())->forCallable(StaticChild::plain(...));

        self::assertSame(['admin.only'], $requirements->capabilityKeys(), 'the class the action was called on carries #[Auth]');
    }

    #[Test]
    #[DataProvider('forms')]
    public function theKernelAnswersEveryFormTheSame(string $action, Closure $handler): void
    {
        foreach ([['anonymous', false, [], 401], ['logged in without the capability', true, [], 403], ['granted', true, ['admin.only'], 200]] as [$caller, $authenticated, $granted, $status]) {
            $harness = KernelHarness::create()->route('target', '/target', $handler());
            $harness->service(AuthenticatorInterface::class, new StubAuthenticator($authenticated));
            $harness->service(CapabilityCheckerInterface::class, new StubCapabilityChecker($granted));

            $response = $harness->handle((new ServerRequest('GET', '/target'))->withHeader('Accept', 'application/json'));

            self::assertSame($status, $response->getStatusCode(), sprintf('%s, %s', $action, $caller));
        }
    }

    /**
     * The opt-out of `StaticBase::open()` is inherited by the subclass, so it
     * does not count: both actions are protected by the subclass.
     *
     * @return iterable<string, array{string, Closure(): mixed}>
     */
    public static function forms(): iterable
    {
        yield 'plain: array' => ['plain', static fn (): array => [StaticChild::class, 'plain']];

        yield 'plain: first-class callable' => ['plain', static fn (): Closure => StaticChild::plain(...)];

        yield 'plain: fromCallable' => ['plain', static fn (): Closure => self::fromCallable([StaticChild::class, 'plain'])];

        yield 'open: array' => ['open', static fn (): array => [StaticChild::class, 'open']];

        yield 'open: first-class callable' => ['open', static fn (): Closure => StaticChild::open(...)];

        yield 'open: fromCallable' => ['open', static fn (): Closure => self::fromCallable([StaticChild::class, 'open'])];
    }

    /**
     * @param array{0: class-string, 1: string} $callable
     */
    private static function fromCallable(array $callable): Closure
    {
        return Closure::fromCallable($callable);
    }
}
