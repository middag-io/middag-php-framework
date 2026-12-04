<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Tooling;

use Middag\Framework\Persistence\Collection;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Persistence\Relation\BelongsTo;
use Middag\Framework\Persistence\Relation\BelongsToMany;
use Middag\Framework\Persistence\Relation\HasMany;
use Middag\Framework\Persistence\Relation\HasOne;
use Middag\Framework\Persistence\Relation\Relation;
use Middag\Framework\Tests\Persistence\CollectionContractTest;
use Middag\Framework\Tests\Persistence\ModelContractTest;
use Middag\Framework\Tests\Persistence\ModelQueryContractTest;
use Middag\Framework\Tests\Persistence\RelationContractTest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * FW-013: every public method of Model, ModelQuery, Relation (and its four
 * implementations) and Collection has a contract test. A contract test names
 * the method it proves with `#[ProvesMethod]`; this test reads those markers
 * and the public surface by reflection and asserts the difference is empty, in
 * both directions (a marker for a method that no longer exists fails too).
 *
 * @internal
 */
#[CoversNothing]
final class PersistenceContractCoverageTest extends TestCase
{
    /**
     * @param class-string       $class
     * @param list<class-string> $testClasses
     */
    #[Test]
    #[DataProvider('surfaces')]
    public function noPublicMethodIsWithoutAContractTest(string $class, array $testClasses): void
    {
        $public = [];
        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() === $class) {
                $public[] = $method->getName();
            }
        }

        $proven = $this->provenMethods($class, $testClasses);

        self::assertSame([], array_values(array_diff($public, $proven)), sprintf('Public methods of %s without a contract test.', $class));
        self::assertSame([], array_values(array_diff($proven, $public)), sprintf('Contract tests naming a method %s does not declare.', $class));
    }

    /**
     * Contract class => test classes holding the markers. Only methods a class
     * declares itself count: an inherited one belongs to its declaring class.
     *
     * @return array<string, array{class-string, list<class-string>}>
     */
    public static function surfaces(): array
    {
        return [
            'Model' => [Model::class, [ModelContractTest::class]],
            'ModelQuery' => [ModelQuery::class, [ModelQueryContractTest::class]],
            'Relation' => [Relation::class, [RelationContractTest::class]],
            'HasOne' => [HasOne::class, [RelationContractTest::class]],
            'HasMany' => [HasMany::class, [RelationContractTest::class]],
            'BelongsTo' => [BelongsTo::class, [RelationContractTest::class]],
            'BelongsToMany' => [BelongsToMany::class, [RelationContractTest::class]],
            'Collection' => [Collection::class, [CollectionContractTest::class]],
        ];
    }

    #[Test]
    public function aMarkerPointsAtARealTestMethod(): void
    {
        // A marker is only worth something on a method PHPUnit runs.
        foreach (self::surfaces() as [, $testClasses]) {
            foreach ($testClasses as $testClass) {
                foreach ((new ReflectionClass($testClass))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                    if ($method->getAttributes(ProvesMethod::class) === []) {
                        continue;
                    }

                    self::assertNotSame([], $method->getAttributes(Test::class), sprintf('%s::%s() carries #[ProvesMethod] but is not a #[Test].', $testClass, $method->getName()));
                }
            }
        }
    }

    /**
     * @param class-string       $class
     * @param list<class-string> $testClasses
     *
     * @return list<string>
     */
    private function provenMethods(string $class, array $testClasses): array
    {
        $proven = [];
        foreach ($testClasses as $testClass) {
            foreach ((new ReflectionClass($testClass))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                foreach ($method->getAttributes(ProvesMethod::class) as $attribute) {
                    $marker = $attribute->newInstance();
                    if ($marker->class === $class) {
                        $proven[$marker->method] = $marker->method;
                    }
                }
            }
        }

        return array_values($proven);
    }
}
