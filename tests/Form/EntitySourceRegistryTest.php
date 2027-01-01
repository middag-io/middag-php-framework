<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form;

use Middag\Framework\Form\ChoiceContext;
use Middag\Framework\Form\Contract\EntitySourceInterface;
use Middag\Framework\Form\EntitySourceRegistry;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Tests\Form\Fixture\StudentSource;
use Middag\Ui\Form\Group;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 */
#[CoversClass(EntitySourceRegistry::class)]
final class EntitySourceRegistryTest extends TestCase
{
    #[Test]
    public function resolvesAregisteredSourceByKey(): void
    {
        $registry = new EntitySourceRegistry();
        $registry->register('customers', $this->source([
            ['value' => 1, 'label' => 'Ada'],
            ['value' => 2, 'label' => 'Alan'],
        ]));

        self::assertSame(
            [['value' => 1, 'label' => 'Ada'], ['value' => 2, 'label' => 'Alan']],
            $registry->resolve('customers', new ChoiceContext('customer_id')),
        );
    }

    #[Test]
    public function asksTheSourceWhatMayBeChosen(): void
    {
        $registry = new EntitySourceRegistry();
        $registry->register('students', new StudentSource());

        self::assertSame(
            [['value' => 10, 'label' => 'Ana', 'allowed' => true]],
            $registry->choosable('students', new ChoiceContext('student_id', ['school' => 1]), [10, 20]),
        );
    }

    #[Test]
    public function theSearchOfAFieldReadsTheScopeFromTheForm(): void
    {
        $registry = new EntitySourceRegistry();
        $registry->register('students', new StudentSource());
        $schema = [Group::of('row')->fields(
            FieldFactory::text('title'),
            FieldFactory::entityPicker('student_id')->source('students')->scope(['school' => 2]),
        )];

        self::assertSame([['value' => 20, 'label' => 'Bia']], $registry->searchField($schema, 'student_id'));
        self::assertSame([], $registry->searchField($schema, 'student_id', 'Ana'));
    }

    #[Test]
    #[DataProvider('fieldsWithNoSource')]
    public function theSearchOfAFieldWithNoSourceIsRefused(string $field, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        (new EntitySourceRegistry())->searchField([FieldFactory::text('title'), FieldFactory::entityPicker('owner')->source('users')], $field);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function fieldsWithNoSource(): iterable
    {
        yield 'not a picker' => ['title', 'The field "title" names no entity source.'];

        yield 'not in the form' => ['missing', 'The form has no field "missing".'];

        yield 'not registered' => ['owner', 'Entity source not registered: users'];
    }

    #[Test]
    public function forwardsSearchAndLimitToTheSource(): void
    {
        $source = new class implements EntitySourceInterface {
            public string $search = '';

            public int $limit = 0;

            public ?ChoiceContext $context = null;

            public function resolve(ChoiceContext $context, string $search = '', int $limit = 20): array
            {
                $this->context = $context;
                $this->search = $search;
                $this->limit = $limit;

                return [];
            }

            public function choosable(ChoiceContext $context, array $values): array
            {
                return [];
            }
        };

        $registry = new EntitySourceRegistry();
        $registry->register('agents', $source);
        $context = new ChoiceContext('agent_id', ['team' => 7]);
        $registry->resolve('agents', $context, 'ad', 5);

        self::assertSame($context, $source->context);
        self::assertSame('ad', $source->search);
        self::assertSame(5, $source->limit);
    }

    #[Test]
    public function reportsWhetherAkeyIsRegistered(): void
    {
        $registry = new EntitySourceRegistry();
        self::assertFalse($registry->has('customers'));

        $registry->register('customers', $this->source([]));

        self::assertTrue($registry->has('customers'));
    }

    #[Test]
    public function throwsWhenResolvingAnUnregisteredKey(): void
    {
        $registry = new EntitySourceRegistry();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Entity source not registered: missing');

        $registry->resolve('missing', new ChoiceContext('owner'));
    }

    /**
     * @param array<int, array{value: mixed, label: string}> $rows
     */
    private function source(array $rows): EntitySourceInterface
    {
        return new readonly class($rows) implements EntitySourceInterface {
            /** @param array<int, array{value: mixed, label: string}> $rows */
            public function __construct(private array $rows) {}

            public function resolve(ChoiceContext $context, string $search = '', int $limit = 20): array
            {
                return $this->rows;
            }

            public function choosable(ChoiceContext $context, array $values): array
            {
                return [];
            }
        };
    }
}
