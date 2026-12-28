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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[CoversClass(CompareTranslationsCommand::class)]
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
        array_map(unlink(...), glob($this->folder . '/*') ?: []);
        rmdir($this->folder);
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
            debug: true,
            authenticator: NoAuthenticator::None,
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

    private function write(string $file, string $content): void
    {
        file_put_contents($this->folder . '/' . $file, $content);
    }
}
