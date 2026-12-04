<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver;

use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\ProbeController;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\QueryDto;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * `#[MapQueryString]` on the framework's request serializer gives the same
 * results as on Symfony's own wiring, on 7.4 and on 8.1.
 *
 * The case table follows `RequestPayloadValueResolverTest` of
 * `symfony/http-kernel` 7.4 and 8.1 (the `testQueryString*`,
 * `testQueryValidationErrorCustomStatusCode` and `testRequestInputTypeMismatch`
 * groups), restricted to behaviour that is the same on both lines: the query
 * is read in the `csv` format (so `"2"` becomes an int), the failure status
 * defaults to 404 and the body is never read.
 *
 * @internal
 */
#[CoversNothing]
final class MapQueryStringParityTest extends TestCase
{
    #[Test]
    public function mapsTheQueryStringWithSnakeCaseNamesAndTypeConversion(): void
    {
        $probe = $this->dispatch(Request::create('/?page_number=2&search_term=moodle'), 'query');

        self::assertEquals([new QueryDto(2, 'moodle')], $probe->received);
    }

    #[Test]
    public function theBodyIsNotReadByTheQueryAttribute(): void
    {
        $this->assertFails(Request::create('/', 'POST', ['page_number' => '2', 'search_term' => 'x']), 'query', 404);
    }

    #[Test]
    public function aConstraintViolationIs404ByDefault(): void
    {
        $this->assertFails(Request::create('/?page_number=0&search_term=x'), 'query', 404, static function (ValidationFailedException $e): void {
            self::assertSame('pageNumber', $e->getViolations()[0]->getPropertyPath());
        });
    }

    #[Test]
    public function aTypeMismatchIs404ByDefault(): void
    {
        $this->assertFails(Request::create('/?page_number=abc&search_term=x'), 'query', 404);
    }

    #[Test]
    public function aMissingRequiredParameterIs404ByDefault(): void
    {
        $this->assertFails(Request::create('/?search_term=x'), 'query', 404);
    }

    #[Test]
    #[IgnoreDeprecations] // Symfony 8.2 deprecates the PHP-name key, which is what this case sends
    public function aCamelCaseKeyIsNotTheWireName(): void
    {
        $this->assertFails(Request::create('/?pageNumber=2&searchTerm=x'), 'query', 404);
    }

    #[Test]
    public function aCustomValidationFailedStatusCodeIs422(): void
    {
        $this->assertFails(Request::create('/?page_number=0&search_term=x'), 'queryStatus', 422, static function (ValidationFailedException $e): void {
            self::assertNotEmpty($e->getViolations());
        });
    }

    /**
     * @param null|callable(ValidationFailedException): mixed $assert
     */
    private function assertFails(Request $request, string $action, int $status, ?callable $assert = null): void
    {
        try {
            $this->dispatch($request, $action);
        } catch (HttpException $httpException) {
            self::assertSame($status, $httpException->getStatusCode());
            $previous = $httpException->getPrevious();
            self::assertInstanceOf(ValidationFailedException::class, $previous);

            if ($assert !== null) {
                $assert($previous);
            }

            return;
        }

        self::fail('The mapping should have failed.');
    }

    private function dispatch(Request $request, string $action): ProbeController
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(ProbeController::class, ProbeController::class)->addTag('controller.service_arguments');
        });

        $harness->handle($request, ProbeController::class . '::' . $action);

        $probe = $harness->container->get(ProbeController::class);
        self::assertInstanceOf(ProbeController::class, $probe);

        return $probe;
    }
}
