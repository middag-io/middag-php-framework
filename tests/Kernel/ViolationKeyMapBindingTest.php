<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel;

use Closure;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Validation\ValidationErrorBag;
use Middag\Framework\Kernel\ContainerFactory;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Fixture\Container\PublishForTestPass;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validation;

/**
 * The key map is a private service of the container. A host adapter that binds
 * its own under the class name, as a definition or as an alias, changes the
 * keys of every message the HTTP answer and the form engine render.
 *
 * @internal
 */
#[CoversClass(HttpKernelFactory::class)]
#[CoversClass(ViolationKeyMap::class)]
final class ViolationKeyMapBindingTest extends TestCase
{
    protected function tearDown(): void
    {
        Model::unsetEventDispatcher();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
    }

    #[Test]
    public function withoutAHostBindingTheDefaultKeysAreUsed(): void
    {
        $container = $this->build(static function (ContainerBuilder $builder): void {});

        self::assertSame(['validation.length.too_short', 'validation.length.too_short'], $this->keys($container));
    }

    #[Test]
    public function theDefaultKeyMapIsAPrivateServiceUnderTheClassName(): void
    {
        $builder = new ContainerBuilder();
        HttpKernelFactory::register($builder);

        self::assertFalse($builder->getDefinition(ViolationKeyMap::class)->isPublic());
    }

    #[Test]
    public function aHostDefinitionUnderTheIdChangesTheKeysOfTheBagAndTheMessages(): void
    {
        $container = $this->build(static function (ContainerBuilder $builder): void {
            $builder->register(ViolationKeyMap::class, ViolationKeyMap::class)
                ->setArguments([[...ViolationKeyMap::DEFAULT_CODE_REFINEMENTS, Assert\Length::TOO_SHORT_ERROR => 'text_too_short']]);
        });

        self::assertSame(['validation.text_too_short', 'validation.text_too_short'], $this->keys($container));
    }

    #[Test]
    public function aHostAliasOfTheIdChangesTheKeysOfTheBagAndTheMessages(): void
    {
        $container = $this->build(static function (ContainerBuilder $builder): void {
            $builder->register('host.violation_key_map', ViolationKeyMap::class)
                ->setArguments([[Assert\Length::TOO_SHORT_ERROR => 'host_short']]);
            $builder->setAlias(ViolationKeyMap::class, 'host.violation_key_map');
        });

        self::assertSame(['validation.host_short', 'validation.host_short'], $this->keys($container));
    }

    /**
     * @return array{string, string} the key the HTTP bag and the form engine give
     */
    private function keys(ContainerInterface $container): array
    {
        $violation = $this->tooShort();

        $bag = $container->get(ValidationErrorBag::class);
        self::assertInstanceOf(ValidationErrorBag::class, $bag);

        $messages = (new ReflectionProperty(FormValidator::class, 'messages'))->getValue($container->get(FormValidator::class));
        self::assertInstanceOf(ViolationMessages::class, $messages);

        return [$bag->messageFor($violation)->key, $messages->fieldMessage($violation)->key];
    }

    private function tooShort(): ConstraintViolationInterface
    {
        $violations = Validation::createValidator()->validate('ab', new Assert\Length(min: 5));
        self::assertCount(1, $violations);

        return $violations[0];
    }

    /**
     * @param Closure(ContainerBuilder): void $host the host bindings, run before the defaults
     */
    private function build(Closure $host): ContainerInterface
    {
        return (new ContainerFactory())->build(new readonly class($host) implements BootstrapInterface {
            /** @param Closure(ContainerBuilder): void $host */
            public function __construct(private Closure $host) {}

            public function configure(ContainerBuilder $builder): void
            {
                ($this->host)($builder);
                HttpKernelFactory::register($builder);
                PublishForTestPass::publish($builder, FormValidator::class, ValidationErrorBag::class);
            }

            public function platform(): string
            {
                return 'test';
            }

            public function getProjectRoot(): string
            {
                return sys_get_temp_dir();
            }

            public function getOptions(): array
            {
                return [];
            }
        });
    }
}
