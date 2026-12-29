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

use Middag\Framework\Tests\Bus\Command\Fixture\RecordingLogger;
use Middag\Framework\Tests\Fixture\Container\PublishForTestPass;
use Middag\Framework\Translation\MissingTexts;
use Middag\Framework\Translation\ScreenText;
use Middag\Framework\Translation\StandaloneTranslator;
use Middag\Framework\Translation\TellingTranslator;
use Middag\Ui\Shared\ValueObject\Translatable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Every text that is missing is said in the log, and not only a label.
 *
 * @internal
 */
#[CoversClass(TellingTranslator::class)]
#[CoversClass(MissingTexts::class)]
#[CoversClass(StandaloneTranslator::class)]
final class TellingTranslatorTest extends TestCase
{
    private RecordingLogger $log;

    private TellingTranslator $translator;

    protected function setUp(): void
    {
        $this->log = new RecordingLogger();
        $container = new ContainerBuilder();
        $container->register(LoggerInterface::class)->setSynthetic(true)->setPublic(true);
        StandaloneTranslator::register($container);
        PublishForTestPass::publish($container, TranslatorInterface::class);
        $container->compile();
        $container->set(LoggerInterface::class, $this->log);

        $translator = $container->get(TranslatorInterface::class);
        self::assertInstanceOf(TellingTranslator::class, $translator);
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['save' => 'Save', 'undo' => 'Undo'], 'en');
        $translator->addResource('array', ['save' => 'Guardar'], 'pt');
        $this->translator = $translator;
    }

    #[Test]
    public function aTextOfTheReferenceLanguageIsSaidOnce(): void
    {
        self::assertSame(['Undo', 'Undo', 'Guardar'], [$this->translator->trans('undo', locale: 'pt_BR'), $this->translator->trans('undo', locale: 'pt_BR'), $this->translator->trans('save', locale: 'pt_BR')]);
        self::assertSame([['key' => 'undo', 'domain' => 'messages', 'locale' => 'pt_BR']], $this->told());
    }

    #[Test]
    public function aKeyThatNoLanguageHasIsSaidOnceForEachLanguage(): void
    {
        $this->translator->setLocale('pt');

        self::assertSame(['svae', 'svae', 'svae'], [$this->translator->trans('svae'), $this->translator->trans('svae', locale: 'pt'), $this->translator->trans('svae', locale: 'en')]);
        self::assertSame(['pt', 'en'], array_column($this->told(), 'locale'));
    }

    #[Test]
    public function whatIsNotMissingSaysNothing(): void
    {
        $this->translator->trans('');
        $this->translator->trans(null);
        $this->translator->trans('save');
        $this->translator->trans('A sentence that is its own id.');
        $this->translator->trans('This value should not be blank.', domain: 'validators', locale: 'pt_BR');

        self::assertSame([], $this->told());
    }

    #[Test]
    public function theOneThatAnApplicationRegistersWithItsFilesSaysItToo(): void
    {
        $container = new ContainerBuilder();
        $container->register(LoggerInterface::class)->setSynthetic(true)->setPublic(true);
        $container->register('app.translator', Translator::class)
            ->setFactory([StandaloneTranslator::class, 'create'])
            ->addMethodCall('addLoader', ['array', new Definition(ArrayLoader::class)])
            ->addMethodCall('addResource', ['array', ['undo' => 'Undo'], 'en']);
        $container->setAlias(TranslatorInterface::class, 'app.translator')->setPublic(true);
        StandaloneTranslator::register($container);
        $container->compile();
        $container->set(LoggerInterface::class, $this->log);
        $translator = $container->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorInterface::class, $translator);

        self::assertSame('Undo', $translator->trans('undo', locale: 'pt'));
        self::assertSame(['undo'], array_column($this->told(), 'key'));
    }

    #[Test]
    public function aLabelIsNotSaidTwice(): void
    {
        $this->translator->setLocale('pt');
        $texts = new ScreenText($this->translator, StandaloneTranslator::probe($this->translator), $missing = new MissingTexts($this->log));
        $this->translator->tellTo($missing);

        self::assertSame(['Undo', 'svae'], [$texts->of(Translatable::of('undo', 'messages')), $texts->of(Translatable::of('svae', 'messages'))]);
        self::assertSame(['undo', 'svae'], array_column($this->told(), 'key'));
    }

    #[Test]
    public function eachVersionSaysItOnceForAllTheRequests(): void
    {
        $pool = new ArrayAdapter();

        foreach (['1.0', '1.0', '1.1'] as $version) {
            foreach (['pt', 'es'] as $language) {
                (new MissingTexts($this->log, $pool, $version))->nowhere('svae', 'messages', $language);
            }
        }

        self::assertSame(['pt', 'es', 'pt', 'es'], array_column($this->told(), 'locale'));
    }

    #[Test]
    public function aLanguageHalfDoneIsSaidInPartsAndEveryTextIsSaid(): void
    {
        $missing = new MissingTexts($this->log, new ArrayAdapter(), '1.0');

        foreach ([21, 21, 5, 0] as $lines) {
            $this->log->records = [];

            for ($text = 0; $text < 45; ++$text) {
                $missing->nowhere('text.' . $text, 'messages', 'pt');
            }

            self::assertCount($lines, $this->log->records);
            $missing->reset();
        }
    }

    #[Test]
    public function withNoVersionItIsSaidAgainTheNextDay(): void
    {
        $clock = new MockClock();
        $pool = new ArrayAdapter(clock: $clock);

        foreach ([0, 3600, 86_400] as $later) {
            $clock->sleep($later);
            (new MissingTexts($this->log, $pool))->nowhere('svae', 'messages', 'pt');
        }

        self::assertCount(2, $this->told());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function told(): array
    {
        return array_column($this->log->records, 'context');
    }
}
