<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Validation;

use Middag\Framework\Http\Serializer\RequestSerializerDefinitions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Middag\Framework\Tests\Fixture\Container\PublishForTestPass;

/**
 * @internal
 */
#[CoversClass(RequestSerializerDefinitions::class)]
final class HostValidatorOverrideTest extends TestCase
{
    private static ?ValidatorInterface $built = null;

    protected function setUp(): void
    {
        self::$built = null;
    }

    #[Test]
    public function aHostValidatorBoundByTheValidatorIdIsKeptAndAnsweredToTheInterface(): void
    {
        $container = new ContainerBuilder();
        $container->register('validator', ValidatorInterface::class)
            ->setFactory([self::class, 'hostValidator'])
            ->setPublic(true);
        RequestSerializerDefinitions::register($container);
        PublishForTestPass::publish($container, 'validator', ValidatorInterface::class);
        $container->compile();

        $viaId = $container->get('validator');

        self::assertSame(self::$built, $viaId);
        self::assertSame($viaId, $container->get(ValidatorInterface::class));
    }

    #[Test]
    public function aHostValidatorBoundByTheInterfaceIsKeptAndAnsweredToTheValidatorId(): void
    {
        $container = new ContainerBuilder();
        $container->register(ValidatorInterface::class, ValidatorInterface::class)
            ->setFactory([self::class, 'hostValidator'])
            ->setPublic(true);
        RequestSerializerDefinitions::register($container);
        PublishForTestPass::publish($container, 'validator', ValidatorInterface::class);
        $container->compile();

        $viaId = $container->get('validator');

        self::assertSame($viaId, $container->get(ValidatorInterface::class));
        self::assertSame(self::$built, $viaId);
    }

    public static function hostValidator(): ValidatorInterface
    {
        return self::$built ??= Validation::createValidator();
    }
}
