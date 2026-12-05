<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Translation;

use Middag\Framework\Form\ConditionEvaluator;
use Middag\Framework\Form\Field\TextField;
use Middag\Framework\Form\FormValidator;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Tests\Fixture\Container\PublishForTestPass;
use Middag\Framework\Translation\CatalogueTranslationProbe;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Framework\Translation\StandaloneTranslator;
use Middag\Framework\Translation\TranslationProbeInterface;
use Middag\Ui\Form\FieldMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
#[CoversClass(StandaloneTranslator::class)]
final class TranslatorBindingTest extends TestCase
{
    #[Test]
    public function theBoundTranslatorIsTheContractsInterfaceOverSymfonysTranslator(): void
    {
        $container = new ContainerBuilder();
        StandaloneTranslator::register($container);
        PublishForTestPass::publish($container, TranslatorInterface::class, TranslationProbeInterface::class);
        $container->compile();

        $translator = $container->get(TranslatorInterface::class);

        self::assertInstanceOf(TranslatorInterface::class, $translator);
        self::assertInstanceOf(Translator::class, $translator);
        self::assertInstanceOf(CatalogueTranslationProbe::class, $container->get(TranslationProbeInterface::class));
        self::assertFalse($container->has('Middag\Framework\Translation\Contract\TranslatorInterface'));
    }

    #[Test]
    public function aHostTranslatorBoundFirstIsKept(): void
    {
        $host = new class implements TranslatorInterface {
            public function trans(?string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return 'HOST';
            }

            public function getLocale(): string
            {
                return 'en';
            }
        };
        $container = new ContainerBuilder();
        $container->set(TranslatorInterface::class, $host);
        StandaloneTranslator::register($container);

        self::assertSame($host, $container->get(TranslatorInterface::class));
        self::assertFalse($container->has(TranslationProbeInterface::class));
    }

    #[Test]
    public function theValidatorUsesTheBoundTranslator(): void
    {
        $container = new ContainerBuilder();
        StandaloneTranslator::register($container);
        PublishForTestPass::publish($container, TranslatorInterface::class);
        $container->compile();
        $translator = $container->get(TranslatorInterface::class);
        self::assertInstanceOf(Translator::class, $translator);
        $translator->setLocale('pt_BR');

        $errors = (new FormValidator(new ConditionEvaluator(), Validation::createValidatorBuilder()->setTranslator($translator)->setTranslationDomain('validators')->getValidator(), new ViolationMessages(new ViolationKeyMap())))
            ->validate([(new TextField('name'))->required()], []);

        $message = $errors['name'];
        self::assertInstanceOf(FieldMessage::class, $message);
        self::assertNotSame('This value should not be blank.', $message->message);
        self::assertStringContainsString('vazio', $message->message);
    }
}
