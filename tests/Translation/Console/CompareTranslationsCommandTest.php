<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Translation\Console;

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Translation\Console\CompareTranslationsCommand;
use Middag\Framework\Translation\TextFolder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Translation\Dumper\MoFileDumper;
use Symfony\Component\Translation\MessageCatalogue;

/**
 * @internal
 */
#[CoversClass(CompareTranslationsCommand::class)]
#[CoversClass(TextFolder::class)]
final class CompareTranslationsCommandTest extends TestCase
{
    private const string XLF = '<?xml version="1.0" encoding="utf-8"?><xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2"><file source-language="en" datatype="plaintext" original="f"><body><trans-unit id="1" resname="pay"><source>pay</source><target>%s</target></trans-unit></body></file></xliff>';

    private string $folder = '';

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/mfw-texts-' . bin2hex(random_bytes(6));
        mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->folder);
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }

    #[Test]
    public function aLanguageThatIsNotTheSameEndsWithOneAndEachTextIsNamed(): void
    {
        $this->write('shop.en.php', '<?php return ["save" => "Save", "undo" => "Undo", "bad" => "Until %day%"];');
        $this->write('shop.pt_BR.json', '{"save": "Salvar", "bad": "Até %dia%", "old": "Antigo"}');
        $this->write('README.md', '# Texts');

        $tester = $this->compare([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(<<<'TXT'
            pt_BR: shop "undo" is missing
            pt_BR: shop "old" is not in "en"
            pt_BR: shop "bad" has other values
            The texts are not the same as the ones of "en".

            TXT, $tester->getDisplay(true));

        $json = json_decode($this->compare(['--format' => 'json'])->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(['reference' => 'en', 'languages' => ['en', 'pt_BR'], 'different' => [['language' => 'pt_BR', 'domain' => 'shop', 'missing' => ['undo'], 'extra' => ['old'], 'values' => ['bad']]]], $json);
    }

    #[Test]
    public function aWholeFileThatIsMissingIsEveryTextOfIt(): void
    {
        $this->write('shop.en.php', '<?php return ["save" => "Save"];');
        $this->write('shop.pt_BR.php', '<?php return ["save" => "Salvar"];');
        $this->write('mail.en.xlf', sprintf(self::XLF, 'Pay'));

        self::assertStringContainsString('pt_BR: mail "pay" is missing', $this->compare([])->getDisplay());

        $this->write('mail.pt_BR.xlf', sprintf(self::XLF, 'Pagar'));

        $tester = $this->compare([]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('1 language(s) compared with "en": all the same.', $tester->getDisplay());
    }

    #[Test]
    public function anotherLanguageMayBeTheReference(): void
    {
        $this->write('shop+intl-icu.pt_BR.php', '<?php return ["save" => "Salvar"];');
        $this->write('shop.en.php', '<?php return ["save" => "Save", "undo" => "Undo"];');

        self::assertStringContainsString('en: shop "undo" is not in "pt_BR"', $this->compare(['--reference' => 'pt-BR'])->getDisplay());
    }

    /**
     * The folder `languages/` of a plugin of WordPress: the ids of the `.pot` are
     * the texts of the reference language.
     */
    #[Test]
    public function theTextsOfWordPressAreCompared(): void
    {
        $this->write('shop.pot', self::po(['Save' => '', 'Undo' => '', 'Hello %s, you have %d points' => '', '100%% of %1$s' => ''], ['%d person' => ['%d people', '', '']]));
        $this->write('shop-pt_BR.po', self::po(
            ['Save' => 'Salvar', 'Undo' => '', 'Hello %s, you have %d points' => 'Você tem %2$d pontos, %1$s', '100%% of %1$s' => '100%% de %1$d'],
            ['%d person' => ['%d people', 'uma pessoa', '%d pessoas']],
        ));
        $this->write('shop-pt_BR.mo', 'made from the other one, and not read');
        $this->write('shop-pt_BR.l10n.php', '<?php return ["messages" => []];');
        $this->write('shop-es_ES.po', self::po(['Save' => 'Guardar', 'Undo' => 'Deshacer', 'Hello %s, you have %d points' => 'Hola %s, tienes %d puntos', '100%% of %1$s' => '100%% de %1$s'], ['%d person' => ['%d people', '%d persona', '']]));

        $tester = $this->compare([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(<<<'TXT'
            es_ES: shop "%d person|%d people" is missing
            pt_BR: shop "Undo" is missing
            pt_BR: shop "100%% of %1$s" has other values
            The texts are not the same as the ones of "en".

            TXT, $tester->getDisplay(true));
    }

    /**
     * A translation that was lost whole, or whose file has a name that says no
     * language, must not pass as one that is the same.
     */
    #[Test]
    public function withNoLanguageToCompareTheCallIsWrong(): void
    {
        $this->write('shop.pot', self::po(['Save' => '']));
        $this->write('pt_BR.po', self::po(['Save' => 'Salvar']));

        foreach ([[], ['--format' => 'json']] as $options) {
            $tester = $this->compare($options);

            self::assertSame(Command::INVALID, $tester->getStatusCode());
            self::assertStringContainsString('no other language to compare', $tester->getDisplay());
        }
    }

    /**
     * `Order` of a menu and `Order` of a list are two texts in gettext.
     */
    #[Test]
    public function theSameTextInTwoContextsIsTwoTexts(): void
    {
        $contexts = static fn (string $menu, string $list): string => self::po(['Order' => $menu === '' ? '' : 'Pedido'])
            . "msgctxt \"menu\"\nmsgid \"Order\"\nmsgstr \"{$menu}\"\n\n"
            . "msgctxt \"\"\n\"a \\\"list\\\"\"\nmsgid \"\"\n\"Order\"\nmsgstr \"{$list}\"\n";
        $this->write('shop.pot', $contexts('', ''));
        $this->write('shop-pt_BR.po', $contexts('Pedidos', ''));

        $tester = $this->compare([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringStartsWith("pt_BR: shop \"Order (a \"list\")\" is missing\nThe texts", $tester->getDisplay(true));

        unlink($this->folder . '/shop-pt_BR.po');
        $catalogue = new MessageCatalogue('pt_BR', ['shop' => ['Order' => 'Pedido', "menu\x04Order" => 'Pedidos', "a \"list\"\x04Order" => 'Ordem']]);
        $this->write('shop-pt_BR.mo', (new MoFileDumper())->formatCatalogue($catalogue, 'shop'));

        self::assertSame(Command::SUCCESS, $this->compare([])->getStatusCode());
    }

    /**
     * The tools of gettext break a long line where they want.
     */
    #[Test]
    public function aContextThatBreaksAfterAQuoteIsTheSameOne(): void
    {
        $text = static fn (string $context, string $translation): string => self::po(['Save' => $translation === '' ? '' : 'Salvar'])
            . "msgctxt {$context}\nmsgid \"Order\"\nmsgstr \"{$translation}\"\n";
        $this->write('shop.pot', $text('"the \"list\" of \\\ orders"', ''));
        $this->write('shop-pt_BR.po', $text("\"\"\n\"the \\\"list\\\"\"\n\" of \\\\\"\n\" orders\"", 'Pedido'));

        $tester = $this->compare([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
    }

    #[Test]
    public function aBinaryFileOfGettextIsReadWhenItIsAlone(): void
    {
        $this->write('shop.pot', self::po(['Save' => '', 'Undo' => '']));
        $catalogue = new MessageCatalogue('pt_BR', ['shop' => ['Save' => 'Salvar']]);
        $this->write('shop-pt_BR.mo', (new MoFileDumper())->formatCatalogue($catalogue, 'shop'));

        self::assertStringContainsString('pt_BR: shop "Undo" is missing', $this->compare([])->getDisplay());

        $catalogue->set('Undo', 'Desfazer', 'shop');
        $this->write('shop-pt_BR.mo', (new MoFileDumper())->formatCatalogue($catalogue, 'shop'));

        self::assertSame(Command::SUCCESS, $this->compare([])->getStatusCode());
    }

    /**
     * The folder `lang/` of a plugin of Moodle. The file ends the process when it
     * is run outside Moodle, so it is read and not run.
     */
    #[Test]
    public function theTextsOfMoodleAreCompared(): void
    {
        $head = "<?php\ndefined('MOODLE_INTERNAL') || die();\n// \$string['old'] = 'Not a text';\n";
        $this->write('en/local_shop.php', $head . <<<'PHP'
            $string['pluginname'] = 'Shop';
            $string['undo'] = "Undo";
            $string['week'] = 'Week {$a}';
            $string['quote'] = 'It\'s ' . 'yours, {$a->name}';
            $string['help'] = <<<'EOF'
            Two lines
            for {$a}
            EOF;
            PHP);
        $this->write('pt_br/local_shop.php', $head . <<<'PHP'
            $string['pluginname'] = 'Loja';
            $string['undo'] = '';
            $string['week'] = 'Semana';
            $string['quote'] = 'É seu, {$a->name}';
            $string['help'] = 'Para {$a}';
            PHP);
        $this->write('en/deprecated.txt', 'old,local_shop');

        $tester = $this->compare([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(<<<'TXT'
            pt_br: local_shop "undo" is missing
            pt_br: local_shop "week" has other values
            The texts are not the same as the ones of "en".

            TXT, $tester->getDisplay(true));
    }

    /**
     * A plugin has no console, and its job calls the file that Composer installs.
     */
    #[Test]
    public function itRunsAloneWithNoApplication(): void
    {
        $this->write('en/local_shop.php', "<?php \$string['undo'] = 'Undo';");
        $this->write('pt_br/local_shop.php', "<?php \$string['other'] = 'Outro';");

        $process = new Process([PHP_BINARY, __DIR__ . '/../../../bin/middag-compare-translations', $this->folder]);
        $process->run();

        self::assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('pt_br: local_shop "undo" is missing', $process->getOutput());
    }

    #[Test]
    public function aFolderWithNoReferenceAndAFormatThatDoesNotExistAreWrongCalls(): void
    {
        $this->write('shop.pt_BR.php', '<?php return [];');

        self::assertSame(Command::INVALID, $this->compare([])->getStatusCode());
        self::assertSame(Command::INVALID, $this->compare(['folder' => $this->folder . '/none'])->getStatusCode());
        self::assertSame(Command::INVALID, $this->compare(['--format' => 'xml'])->getStatusCode());
    }

    #[Test]
    public function theConsoleOfAnApplicationHasIt(): void
    {
        $app = StandaloneApp::create(
            projectDir: __DIR__ . '/../../Fixtures/App',
            authenticator: NoAuthenticator::None,
            debug: true,
            accessDefault: AccessDefault::Public,
            environment: 'test',
        );

        self::assertTrue($app->console()->has(CompareTranslationsCommand::NAME));
    }

    /**
     * @param array<string, string> $input
     */
    private function compare(array $input): CommandTester
    {
        $tester = new CommandTester(new CompareTranslationsCommand());
        $tester->execute($input + ['folder' => $this->folder]);

        return $tester;
    }

    /**
     * @param array<string, string>                        $texts
     * @param array<string, array{string, string, string}> $plurals singular => the plural and the two forms
     */
    private static function po(array $texts, array $plurals = []): string
    {
        $file = "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\n";

        foreach ($texts as $id => $text) {
            $file .= sprintf("#: shop.php:1\nmsgid \"%s\"\nmsgstr \"%s\"\n\n", $id, $text);
        }

        foreach ($plurals as $id => [$plural, $one, $many]) {
            $file .= sprintf("msgid \"%s\"\nmsgid_plural \"%s\"\nmsgstr[0] \"%s\"\nmsgstr[1] \"%s\"\n\n", $id, $plural, $one, $many);
        }

        return $file;
    }

    private function write(string $file, string $content): void
    {
        if (!is_dir(dirname($this->folder . '/' . $file))) {
            mkdir(dirname($this->folder . '/' . $file));
        }

        file_put_contents($this->folder . '/' . $file, $content);
    }
}
