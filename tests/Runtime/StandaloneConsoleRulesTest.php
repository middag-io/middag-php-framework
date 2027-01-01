<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use Closure;
use LogicException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\StandaloneConsole;
use Middag\Framework\Runtime\Internal\UnattendedInput;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleRuntimeException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Throwable;

/**
 * The two rules of the console with no host: a wrong call ends with 2, and with
 * nobody at a terminal the answer is no.
 *
 * @internal
 */
#[CoversClass(StandaloneConsole::class)]
#[CoversClass(UnattendedInput::class)]
#[CoversClass(StandaloneApp::class)]
final class StandaloneConsoleRulesTest extends TestCase
{
    protected function tearDown(): void
    {
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }

    /**
     * @param array<string, mixed> $call
     */
    #[Test]
    #[DataProvider('calls')]
    public function theExitCodeTellsAWrongCallFromAFailure(array $call, ?Throwable $thrown, int $expected): void
    {
        $code = static fn (): int => $thrown instanceof Throwable ? throw $thrown : Command::SUCCESS;

        self::assertSame($expected, $this->runs($call, $code));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?Throwable, int}>
     */
    public static function calls(): iterable
    {
        $right = ['command' => 'order:send', 'id' => 'o-9'];

        yield 'right' => [$right, null, Command::SUCCESS];

        yield 'a command that does not exist' => [['command' => 'order:sent'], null, Command::INVALID];

        yield 'an argument that is missing' => [['command' => 'order:send'], null, Command::INVALID];

        yield 'an argument that does not exist' => [$right + ['other' => 'x'], null, Command::INVALID];

        yield 'an option that does not exist' => [$right + ['--other' => true], null, Command::INVALID];

        yield 'an option without its value' => [$right + ['--to' => null], null, Command::INVALID];

        yield 'a value that the command refuses' => [$right, new InvalidArgumentException('The id is not an order.'), Command::INVALID];

        yield 'a failure of the work' => [$right, new RuntimeException('The other system is down.'), Command::FAILURE];

        yield 'a failure with the class of the console' => [$right, new ConsoleRuntimeException('The terminal is gone.'), Command::FAILURE];

        yield 'a mistake in the code' => [$right, new LogicException('Never here.'), Command::FAILURE];

        yield 'a failure that has a code' => [$right, new InvalidArgumentException('Refused.', 7), 7];
    }

    /**
     * @param list<string> $line
     */
    #[Test]
    #[DataProvider('lines')]
    public function theLineOfATerminalThatIsWrongEndsWithTwo(array $line, int $expected): void
    {
        self::assertSame($expected, $this->runs(new ArgvInput(['bin/console', ...$line]), static fn (): int => Command::SUCCESS));
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function lines(): iterable
    {
        yield 'right' => [['order:send', 'o-9', '--to=ana'], Command::SUCCESS];

        yield 'a command that does not exist' => [['other:send'], Command::INVALID];

        yield 'an argument that is missing' => [['order:send'], Command::INVALID];

        yield 'an argument too many' => [['order:send', 'o-9', 'o-10'], Command::INVALID];

        yield 'an option that does not exist' => [['order:send', 'o-9', '--other'], Command::INVALID];

        yield 'an option without its value' => [['order:send', 'o-9', '--to'], Command::INVALID];
    }

    #[Test]
    public function theErrorOfACommandHidesOnlyTheSecret(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE);
        $console = new StandaloneConsole('app', new EventDispatcher());
        $console->setAutoExit(false);
        $command = new Command('order:send');
        $command->setCode(static fn (): int => throw new RuntimeException(
            'The other system refused token=abc123 for the order o-9.',
            previous: new LogicException('GET https://ana:hunter2@example.org/orders'),
        ));
        $console->addCommand($command);

        self::assertSame(Command::FAILURE, $console->run(new ArrayInput(['command' => 'order:send']), $output));

        $shown = $output->fetch();
        self::assertStringContainsString('token=[REDACTED] for the order o-9.', $shown);
        self::assertStringContainsString('example.org/orders', $shown);
        self::assertStringNotContainsString('abc123', $shown);
        self::assertStringNotContainsString('hunter2', $shown);
        self::assertStringContainsString('RuntimeException', $shown);
        self::assertStringContainsString(basename(__FILE__) . ':', $shown, 'the trace of -v stays');
    }

    #[Test]
    public function aListenerOfTheApplicationMayChooseAnotherCode(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ConsoleEvents::ERROR, static function (ConsoleErrorEvent $event): void {
            $event->setExitCode(64);
        });

        self::assertSame(64, $this->runs(['command' => 'order:send'], static fn (): int => Command::SUCCESS, new StandaloneConsole('app', $dispatcher)));
    }

    #[Test]
    public function withNoTerminalAYesOrNoQuestionReceivesNoAndTheOthersTheirDefault(): void
    {
        $this->withoutATerminal();
        $answers = $this->answers(new ArrayInput(['command' => 'order:send', 'id' => 'o-9']));

        self::assertSame(['yes by default' => false, 'no by default' => false, 'text' => 'Ana', 'choice' => 'mail', 'again' => false, 'interactive' => false, 'id' => 'o-9', 'to' => 'nobody'], $answers);
    }

    #[Test]
    public function whoGivesTheAnswersIsHeard(): void
    {
        $input = new ArrayInput(['command' => 'order:send', 'id' => 'o-9']);
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, "yes\nyes\nRui\nphone\nyes\n");
        rewind($stream);
        $input->setStream($stream);

        self::assertSame(['yes by default' => true, 'no by default' => true, 'text' => 'Rui', 'choice' => 'phone', 'again' => true, 'interactive' => true, 'id' => 'o-9', 'to' => 'nobody'], $this->answers($input));
    }

    /**
     * @param list<string> $options
     */
    #[Test]
    #[DataProvider('refusals')]
    public function aCommandThatAskedWithNobodyToAnswerEndsWithThree(array $options, bool $asks, int $code, int $expected, ?string $told): void
    {
        $this->withoutATerminal();
        $command = new Command('order:erase');

        foreach ($options as $option) {
            $command->addOption($option, null, InputOption::VALUE_NONE);
        }

        $command->setCode(static function (InputInterface $input, OutputInterface $output) use ($asks, $code): int {
            if ($asks) {
                self::assertFalse((new SymfonyStyle($input, $output))->confirm('Erase?'));
            }

            return $code;
        });
        $console = new StandaloneConsole('app', new EventDispatcher());
        $console->setAutoExit(false);
        $console->addCommand($command);
        $output = new BufferedOutput();

        self::assertSame($expected, $console->run(new ArrayInput(['command' => 'order:erase']), $output));
        $shown = $output->fetch();
        $told === null ? self::assertStringNotContainsString('Nobody can answer', $shown) : self::assertStringContainsString($told, $shown);
    }

    /**
     * @return iterable<string, array{list<string>, bool, int, int, null|string}>
     */
    public static function refusals(): iterable
    {
        yield 'with an option that confirms' => [['yes'], true, Command::SUCCESS, 3, 'confirm with --yes.'];

        yield 'with the option of Symfony' => [['force'], true, Command::SUCCESS, 3, 'confirm with --force.'];

        yield 'with none' => [[], true, Command::SUCCESS, 3, 'run it in a terminal.'];

        yield 'a command that has a code of its own' => [['yes'], true, 7, 7, null];

        yield 'a command that asks nothing' => [['yes'], false, Command::SUCCESS, Command::SUCCESS, null];
    }

    #[Test]
    public function whoSaysNoInteractionReceivesNoToo(): void
    {
        $answers = $this->answers(new ArrayInput(['command' => 'order:send', 'id' => 'o-9', '--no-interaction' => true]));

        self::assertFalse($answers['yes by default']);
        self::assertSame('Ana', $answers['text']);
    }

    #[Test]
    public function theConsoleOfAStandaloneApplicationHasTheRules(): void
    {
        $console = StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            authenticator: NoAuthenticator::None,
            debug: true,
            accessDefault: AccessDefault::Public,
            environment: 'test',
        )->console();
        $console->setAutoExit(false);

        self::assertSame('middag', $console->getName());
        self::assertSame(Command::INVALID, $console->run(new ArrayInput(['command' => 'no:such:command']), new NullOutput()));
    }

    /**
     * @return array<string, mixed>
     */
    private function answers(ArrayInput $input): array
    {
        $answers = [];
        $status = $this->runs($input, static function (InputInterface $input, OutputInterface $output) use (&$answers): int {
            $io = new SymfonyStyle($input, $output);
            $answers = [
                'yes by default' => $io->confirm('Send it?', true),
                'no by default' => $io->confirm('Send it again?', false),
                'text' => $io->ask('Who sends it?', 'Ana'),
                'choice' => $io->choice('How?', ['mail', 'phone'], 'mail'),
                'again' => $io->confirm('Sure?', true),
                'interactive' => $input->isInteractive(),
                'id' => $input->getArgument('id'),
                'to' => $input->getOption('to'),
            ];

            return Command::SUCCESS;
        });

        self::assertSame($answers['interactive'] ? Command::SUCCESS : StandaloneConsole::NOT_CONFIRMED, $status);

        return $answers;
    }

    /**
     * @param array<string, mixed>|InputInterface $call
     */
    private function runs(array|InputInterface $call, Closure $code, ?Application $console = null): int
    {
        $command = new Command('order:send');
        $command->addArgument('id', InputArgument::REQUIRED);
        $command->addOption('to', null, InputOption::VALUE_REQUIRED, '', 'nobody');
        $command->setCode($code);

        $console ??= new StandaloneConsole('app', new EventDispatcher());
        $console->addCommand($command);
        $console->setAutoExit(false);

        return $console->run($call instanceof InputInterface ? $call : new ArrayInput($call), new NullOutput());
    }

    private function withoutATerminal(): void
    {
        if (\defined('STDIN') && stream_isatty(\STDIN)) {
            self::markTestSkipped('The tests run at a terminal: run them with "< /dev/null".');
        }
    }
}
