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

use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Validation\ValidationErrorBag;
use Middag\Framework\Http\ValidationErrorSerializer;
use Middag\Framework\Kernel\ContainerFactory;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Fixture\Container\PublishForTestPass;
use Middag\Framework\Tests\Form\Fixture\PrivateViolations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The real container hands the bound translator to every engine that renders a
 * message with its private values masked, so the form engine and the HTTP
 * answer speak the locale of the host.
 *
 * @internal
 */
#[CoversClass(HttpKernelFactory::class)]
final class ValidationLocaleWiringTest extends TestCase
{
    private const string TEMPLATE = 'This value should be greater than {{ compared_value }}.';

    private const string PORTUGUESE = 'Este valor deve ser maior que other.';

    protected function tearDown(): void
    {
        // build() binds the default Model slot; leave it empty for the next test.
        Model::unsetEventDispatcher();
    }

    #[Test]
    public function aMaskedComparisonIsPortugueseInTheFormEngineAndInTheHttpAnswer(): void
    {
        $container = (new ContainerFactory())->build($this->bootstrap());
        $violation = PrivateViolations::comparison();

        $messages = (new ReflectionProperty(FormValidator::class, 'messages'))->getValue($container->get(FormValidator::class));
        self::assertInstanceOf(ViolationMessages::class, $messages);
        self::assertSame(self::PORTUGUESE, $messages->fieldMessage($violation)->message);

        $bag = $container->get(ValidationErrorBag::class);
        self::assertInstanceOf(ValidationErrorBag::class, $bag);
        $errors = ['amount' => $bag->messageFor($violation)];
        $serializer = $container->get(ValidationErrorSerializer::class);
        self::assertInstanceOf(ValidationErrorSerializer::class, $serializer);

        self::assertSame(self::PORTUGUESE, $serializer->serialize($errors)['amount']['message']);
        self::assertSame(self::PORTUGUESE, json_decode(json_encode($serializer->formErrors($errors), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR)['amount']['message']);
    }

    public static function translator(): Translator
    {
        $translator = new Translator('pt_BR');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', [self::TEMPLATE => 'Este valor deve ser maior que {{ compared_value }}.'], 'pt_BR', 'validators');

        return $translator;
    }

    private function bootstrap(): BootstrapInterface
    {
        return new class implements BootstrapInterface {
            public function configure(ContainerBuilder $builder): void
            {
                $builder->register(TranslatorInterface::class, Translator::class)
                    ->setFactory([ValidationLocaleWiringTest::class, 'translator'])
                    ->setPublic(true);
                HttpKernelFactory::register($builder);
                PublishForTestPass::publish($builder, FormValidator::class, ValidationErrorBag::class, ValidationErrorSerializer::class);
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
        };
    }
}
