<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Translation;

use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\Renderer\InertiaFieldMapper;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Translation\MissingTexts;
use Middag\Framework\Translation\ScreenText;
use Middag\Framework\Translation\StandaloneTranslator;
use Middag\Framework\Translation\TellingTranslator;
use Middag\Framework\Translation\TranslationProbeInterface;
use Middag\Ui\Shared\ValueObject\Translatable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Contracts\Translation\TranslatorTrait;

/**
 * @internal
 */
#[CoversClass(ScreenText::class)]
#[CoversClass(InertiaFieldMapper::class)]
final class ScreenTextTest extends TestCase
{
    #[Test]
    public function aFieldOfTheFormShowsTheTextInTheLanguageOfThePerson(): void
    {
        $log = $this->log();
        $props = $this->mapper($this->translator(), $log)->map(
            FieldFactory::text('name')->label('form.name', 'app')->help('form.name.help', 'app')->placeholder('form.name.example', 'app')->toDefinition(),
        )['props'];

        self::assertSame(['Nome', 'Como aparece no crachá', 'Ana'], [$props['label'], $props['helpText'], $props['placeholder']]);
        self::assertSame([], $log->lines);
    }

    #[Test]
    public function aTextWithoutTranslationShowsInTheReferenceLanguageAndTheLogSaysItOnce(): void
    {
        $log = $this->log();
        $mapper = $this->mapper($this->translator(), $log);
        $field = FieldFactory::text('undo')->label('form.undo', 'app')->toDefinition();

        self::assertSame('Undo', $mapper->map($field)['props']['label']);
        self::assertSame('Undo', $mapper->map($field)['props']['label']);
        self::assertSame(['warning reference form.undo app pt_BR'], $log->lines);
    }

    #[Test]
    public function aTextThatNoLanguageHasShowsItsCodeAndTheLogSaysItOnce(): void
    {
        $log = $this->log();
        $mapper = $this->mapper($this->translator(), $log);
        $field = FieldFactory::text('gone')->label('form.gone', 'app')->toDefinition();

        self::assertSame('form.gone', $mapper->map($field)['props']['label']);
        self::assertSame('form.gone', $mapper->map($field)['props']['label']);
        self::assertSame(['warning code form.gone app pt_BR'], $log->lines);
    }

    /**
     * A line that somebody opened in the file of the language and left empty.
     */
    #[Test]
    public function anEmptyTranslationIsOneThatIsMissing(): void
    {
        $log = $this->log();
        $translator = $this->translator();
        $translator->addResource('array', ['form.undo' => '', 'form.blank' => ' '], 'pt_BR', 'app');
        $translator->addResource('array', ['form.blank' => ''], 'en', 'app');
        $texts = new ScreenText($translator, StandaloneTranslator::probe($translator), new MissingTexts($log));

        self::assertSame('Undo', $texts->of(Translatable::of('form.undo', 'app')));
        self::assertSame('form.blank', $texts->of(Translatable::of('form.blank', 'app')));
        self::assertSame(['warning reference form.undo app pt_BR', 'warning code form.blank app pt_BR'], $log->lines);
    }

    #[Test]
    public function aTextWrittenInTheFormIsShownAsItIs(): void
    {
        $log = $this->log();

        self::assertSame('Any name', $this->mapper($this->translator(), $log)->map(FieldFactory::text('name')->label('Any name')->toDefinition())['props']['label']);
        self::assertSame('form.name', (new ScreenText())->of(Translatable::of('form.name', 'app')));
        self::assertSame([], $log->lines);
    }

    #[Test]
    public function theValuesEnterByName(): void
    {
        self::assertSame('Até 5 pessoas', (new ScreenText($this->translator()))->of(Translatable::of('form.limit', 'app', ['count' => 5])));
    }

    /**
     * In WordPress the id is the sentence in the reference language, and a site
     * in that language has no entry for it.
     */
    #[Test]
    public function aSentenceThatIsItsOwnIdIsNotMissing(): void
    {
        $log = $this->log();
        $host = new class implements TranslatorInterface, TranslationProbeInterface {
            use TranslatorTrait;

            public function has(string $id, ?string $domain = null, ?string $locale = null): bool
            {
                return false;
            }
        };

        $texts = new ScreenText($host, null, new MissingTexts($log));

        self::assertSame('Your name', $texts->of(Translatable::of('Your name', 'my-plugin')));
        self::assertSame('Name', $texts->of(Translatable::of('Name', 'my-plugin')));
        self::assertSame([], $log->lines);
    }

    /**
     * A process that serves for days remembers a limited number of texts.
     */
    #[Test]
    public function theMemoryOfWhatWasSaidHasAnEnd(): void
    {
        $log = $this->log();
        $texts = new ScreenText($this->translator(), null, new MissingTexts($log));

        for ($i = 0; $i < 1100; ++$i) {
            $texts->of(Translatable::of('form.undo', 'app'));
            $texts->of(Translatable::of('gone.' . $i, 'app'));
        }

        self::assertLessThanOrEqual(1000, count($log->lines));
    }

    private function translator(): TellingTranslator
    {
        $translator = StandaloneTranslator::create('pt_BR');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['form.name' => 'Name', 'form.undo' => 'Undo'], 'en', 'app');
        $translator->addResource('array', ['form.name.example' => 'Ana'], 'pt', 'app');
        $translator->addResource('array', ['form.name' => 'Nome', 'form.name.help' => 'Como aparece no crachá', 'form.limit' => 'Até %count% pessoas'], 'pt_BR', 'app');

        return $translator;
    }

    private function mapper(Translator $translator, LoggerInterface $log): InertiaFieldMapper
    {
        $container = new ContainerBuilder();
        $container->register(TranslatorInterface::class, Translator::class)->setSynthetic(true)->setPublic(true);
        $container->register(TranslationProbeInterface::class, TranslationProbeInterface::class)->setSynthetic(true)->setPublic(true);
        $container->register(LoggerInterface::class, LoggerInterface::class)->setSynthetic(true)->setPublic(true);
        $container->register(CacheBindings::SERVICE_ID, ArrayAdapter::class);
        FrameworkDefaults::register($container);
        $container->getDefinition(InertiaFieldMapper::class)->setPublic(true);
        $container->compile();
        $container->set(TranslatorInterface::class, $translator);
        $container->set(TranslationProbeInterface::class, StandaloneTranslator::probe($translator));
        $container->set(LoggerInterface::class, $log);

        $mapper = $container->get(InertiaFieldMapper::class);
        self::assertInstanceOf(InertiaFieldMapper::class, $mapper);

        return $mapper;
    }

    /**
     * @return AbstractLogger&object{lines: list<string>}
     */
    private function log(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $kind = str_contains((string) $message, 'reference language') ? 'reference' : 'code';
                $this->lines[] = implode(' ', [$level, $kind, $context['key'] ?? '', $context['domain'] ?? '', $context['locale'] ?? '']);
            }
        };
    }
}
