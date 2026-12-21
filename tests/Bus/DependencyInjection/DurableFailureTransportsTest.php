<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\DependencyInjection;

use LogicException;
use Middag\Framework\Bus\DependencyInjection\DurableFailureTransports;
use Middag\Framework\Bus\Transport\DoctrineTransportFactory;
use Middag\Framework\Tests\Fixture\FailureStore\ArrayFailureTransportFactory;
use Middag\Framework\Tests\Fixture\FailureStore\SchemelessFailureTransportFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;

/**
 * The compile-time reader of the durable failure transports: a DSN is durable
 * when a registered factory that implements the contract declares its scheme.
 *
 * @internal
 */
#[CoversClass(DurableFailureTransports::class)]
final class DurableFailureTransportsTest extends TestCase
{
    #[Test]
    #[DataProvider('durableDsns')]
    public function aDsnOfADurableFactoryIsDurable(string $dsn): void
    {
        self::assertTrue(DurableFailureTransports::isDurable($this->builder(), $dsn));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function durableDsns(): iterable
    {
        yield 'bare' => ['array-failed://default'];

        yield 'with a query string' => ['array-failed://default?table=example_failed'];

        yield 'with a placeholder after the scheme' => ['array-failed://%env(FAILED_NAME)%'];
    }

    #[Test]
    #[DataProvider('notDurableDsns')]
    public function anyOtherDsnIsNotDurable(string $dsn): void
    {
        self::assertFalse(DurableFailureTransports::isDurable($this->builder(), $dsn));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notDurableDsns(): iterable
    {
        yield 'synchronous' => ['sync://'];

        yield 'in memory' => ['in-memory://'];

        yield 'a factory outside the contract' => ['doctrine://default'];

        yield 'an unregistered scheme' => ['redis://localhost'];

        yield 'a placeholder for the scheme' => ['%env(FAILED_DSN)%'];

        yield 'the scheme without its separator' => ['array-failed:default'];
    }

    #[Test]
    public function theSchemesAreTheDurableFactoriesOnes(): void
    {
        self::assertSame(['array-failed://'], DurableFailureTransports::schemes($this->builder()));
    }

    #[Test]
    public function aFactoryWithoutTheTagIsNotRead(): void
    {
        $builder = new ContainerBuilder();
        $builder->register(ArrayFailureTransportFactory::class, ArrayFailureTransportFactory::class);

        self::assertSame([], DurableFailureTransports::schemes($builder));
        self::assertFalse(DurableFailureTransports::isDurable($builder, 'array-failed://default'));
    }

    #[Test]
    public function aFactoryClassGivenAsAParameterIsResolved(): void
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('failure_factory.class', ArrayFailureTransportFactory::class);
        $builder->register('failure_factory', '%failure_factory.class%')->addTag(DurableFailureTransports::FACTORY_TAG);

        self::assertTrue(DurableFailureTransports::isDurable($builder, 'array-failed://default'));
    }

    #[Test]
    public function aFactoryRegisteredWithoutAClassIsReadByItsId(): void
    {
        $builder = new ContainerBuilder();
        $builder->register(ArrayFailureTransportFactory::class)->addTag(DurableFailureTransports::FACTORY_TAG);

        self::assertTrue(DurableFailureTransports::isDurable($builder, 'array-failed://default'));
    }

    #[Test]
    public function anAutoconfiguredFactoryIsReadBeforeTheAutoconfigurationPass(): void
    {
        $builder = new ContainerBuilder();
        $builder->registerForAutoconfiguration(TransportFactoryInterface::class)->addTag(DurableFailureTransports::FACTORY_TAG);
        $builder->register(ArrayFailureTransportFactory::class, ArrayFailureTransportFactory::class)->setAutoconfigured(true);

        self::assertTrue(DurableFailureTransports::isDurable($builder, 'array-failed://default'));
    }

    #[Test]
    public function anAutoconfiguredDecoratorIsNotReadByItsClass(): void
    {
        $builder = new ContainerBuilder();
        $builder->registerForAutoconfiguration(TransportFactoryInterface::class)->addTag(DurableFailureTransports::FACTORY_TAG);
        $builder->register('some_service', stdClass::class);
        $builder->register('decorator', ArrayFailureTransportFactory::class)->setAutoconfigured(true)->setDecoratedService('some_service');

        self::assertFalse(DurableFailureTransports::isDurable($builder, 'array-failed://default'));
    }

    #[Test]
    public function anAutoconfiguredFactoryIsNotReadWithoutTheTaggingRule(): void
    {
        $builder = new ContainerBuilder();
        $builder->register(ArrayFailureTransportFactory::class, ArrayFailureTransportFactory::class)->setAutoconfigured(true);

        self::assertFalse(DurableFailureTransports::isDurable($builder, 'array-failed://default'));
    }

    #[Test]
    public function aChildDefinitionIsReadThroughItsParent(): void
    {
        $builder = new ContainerBuilder();
        $builder->register('failure_factory.parent', ArrayFailureTransportFactory::class)->setAbstract(true);
        $builder->setDefinition('failure_factory', new ChildDefinition('failure_factory.parent'))->addTag(DurableFailureTransports::FACTORY_TAG);

        self::assertTrue(DurableFailureTransports::isDurable($builder, 'array-failed://default'));
    }

    #[Test]
    public function aSchemeThatIsNotNameColonSlashSlashThrows(): void
    {
        $builder = $this->builder();
        $builder->register(SchemelessFailureTransportFactory::class, SchemelessFailureTransportFactory::class)
            ->addTag(DurableFailureTransports::FACTORY_TAG);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(SchemelessFailureTransportFactory::class);

        DurableFailureTransports::isDurable($builder, 'sync://');
    }

    private function builder(): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        $builder->register(ArrayFailureTransportFactory::class, ArrayFailureTransportFactory::class)
            ->addTag(DurableFailureTransports::FACTORY_TAG);
        $builder->register(DoctrineTransportFactory::class, DoctrineTransportFactory::class)
            ->addTag(DurableFailureTransports::FACTORY_TAG);

        return $builder;
    }
}
