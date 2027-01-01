<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Mail;

use Middag\Framework\Mail\MailerFactory;
use Middag\Framework\Mail\Transport\OwnFailureTransport;
use Middag\Framework\Mail\Transport\RecipientReportingTransport;
use Middag\Framework\Mail\Transport\SendingFailure;
use Middag\Framework\Tests\Http\Client\Support\ServerProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;

/**
 * The text of an error of sending is ours, whatever transport sends.
 *
 * @internal
 */
#[CoversClass(SendingFailure::class)]
#[CoversClass(OwnFailureTransport::class)]
#[CoversClass(RecipientReportingTransport::class)]
#[CoversClass(MailerFactory::class)]
final class SendingFailureTest extends TestCase
{
    private const string THEIRS = 'no such person: ana@example.org, Your receipt';

    private string $program = '';

    protected function tearDown(): void
    {
        if ($this->program !== '') {
            @unlink($this->program);
        }
    }

    #[Test]
    public function theErrorOfALocalProgramHasOurText(): void
    {
        $failure = self::failureOf(MailerFactory::transport($this->dsnOfAProgramThatFails()));

        self::assertInstanceOf(TransportException::class, $failure);
        self::assertSaysNothingOfTheMessage($failure);
        self::assertStringContainsString(self::THEIRS, $failure->getDebug());
    }

    #[Test]
    public function oneThatTriesSeveralHasOurTextAndSoHasTheLog(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<Throwable> */
            public array $errors = [];

            /** @param array<array-key, mixed> $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                if (($context['exception'] ?? null) instanceof Throwable) {
                    $this->errors[] = $context['exception'];
                }
            }
        };
        $one = $this->dsnOfAProgramThatFails();

        $failure = self::failureOf(MailerFactory::transport("failover({$one} {$one})", logger: $logger));

        self::assertSaysNothingOfTheMessage($failure);
        // A version of Symfony that writes the error of each one goes red here.
        array_map(self::assertSaysNothingOfTheMessage(...), $logger->errors);
    }

    /** @param null|'no-login' $mode null when nobody is at the port */
    #[Test]
    #[DataProvider('serversThatFail')]
    public function theErrorOfOneMailServerHasOurText(?string $mode, int $code): void
    {
        if (!\function_exists('proc_open')) {
            self::markTestSkipped('proc_open is unavailable.');
        }

        $port = ServerProcess::freePort();
        $log = (string) tempnam(sys_get_temp_dir(), 'mfw-smtp-');
        $server = $mode === null ? null : new ServerProcess([PHP_BINARY, __DIR__ . '/Support/smtp_server.php', (string) $port, $log, $mode], $port);
        $dsn = 'smtp://shop-user:shop-word@127.0.0.1:' . $port;

        try {
            self::assertOurTextIn($dsn, $code);
        } finally {
            $server?->stop();
            unlink($log);
        }
    }

    /**
     * @return iterable<string, array{null|string, int}>
     */
    public static function serversThatFail(): iterable
    {
        yield 'it refuses the user' => ['no-login', 535];

        yield 'nobody is at the port' => [null, 0];
    }

    /**
     * A program that speaks SMTP, and ends when the message begins. Over a socket, the
     * error of Symfony depends on whether the end arrives before it starts to read. A
     * pipe says that it ended only to who reads it, so here it is always the same one.
     */
    #[Test]
    public function theErrorOfOneThatLeavesInTheMiddleHasOurText(): void
    {
        self::assertOurTextIn($this->dsnOfAProgram("printf '220 test\\r\\n'; read -r hello; printf '250 ok\\r\\n'; read -r from; exit 0", '-bs'), 0);
    }

    #[Test]
    public function theErrorOfAServiceKeepsItsClassItsStatusAndItsAnswer(): void
    {
        $response = (new MockHttpClient(new MockResponse(self::THEIRS, ['http_code' => 422])))->request('POST', 'https://mail.example.org/');
        $failure = self::failureOf(new OwnFailureTransport(self::thatThrows(new HttpTransportException('Unable to send: ' . self::THEIRS, $response, 7))));

        self::assertInstanceOf(HttpTransportException::class, $failure);
        self::assertSaysNothingOfTheMessage($failure);
        self::assertStringContainsString('422', $failure->getMessage());
        self::assertSame(7, $failure->getCode());
        self::assertSame($response, $failure->getResponse());
    }

    #[Test]
    public function aServiceThatGaveNoAnswerIsSaidSo(): void
    {
        $response = (new MockHttpClient(new MockResponse('', ['error' => 'down'])))->request('POST', 'https://mail.example.org/');
        $failure = SendingFailure::of(new HttpTransportException(self::THEIRS, $response));

        self::assertSame('The mail service gave no answer.', $failure->getMessage());

        $zero = $this->createStub(ResponseInterface::class);
        $zero->method('getStatusCode')->willReturn(0);
        self::assertSame('The mail service gave no answer.', SendingFailure::of(new HttpTransportException(self::THEIRS, $zero))->getMessage());
    }

    /**
     * The program closes its answers and goes on reading, so Symfony always finds the end
     * before it reads. It gives this case the code 0, which no server ever said.
     */
    #[Test]
    public function aServerThatLeavesWithNoAnswerIsSaidSo(): void
    {
        $failure = self::failureOf(MailerFactory::transport($this->dsnOfAProgram("printf '220 test\\r\\n'; read -r hello; printf '250 ok'; exec 1>&-; cat > /dev/null", '-bs')));

        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame('The mail server did not take the message. It left with no answer.', $failure->getMessage());
        self::assertSame(0, $failure->getCode());
    }

    #[Test]
    public function anAnswerThatIsNotOfAMailServerIsSaidSo(): void
    {
        $failure = self::failureOf(MailerFactory::transport($this->dsnOfAProgram("printf '220 test\\r\\n'; read -r hello; printf 'bye ana@example.org\\r\\n'; cat > /dev/null", '-bs')));

        self::assertSame('The mail server did not take the message. Its answer has no code.', $failure->getMessage());
        self::assertStringContainsString('bye ana@example.org', $failure->getDebug());
    }

    private static function assertOurTextIn(string $dsn, int $code): void
    {
        $theirs = self::failureOf(Transport::fromDsn($dsn));
        $failure = self::failureOf(MailerFactory::transport($dsn));

        self::assertSame(TransportException::class, $failure::class);
        self::assertSame($theirs::class, $failure::class);
        self::assertSame([$code, $code], [$theirs->getCode(), $failure->getCode()]);
        self::assertSame('The message was not sent: the mail transport failed.', $failure->getMessage());
        self::assertNotInstanceOf(Throwable::class, $failure->getPrevious());
        self::assertStringContainsString($theirs->getMessage(), $failure->getDebug());
    }

    private static function assertSaysNothingOfTheMessage(Throwable $failure): void
    {
        self::assertStringNotContainsString('ana@example.org', $failure->getMessage());
        self::assertStringNotContainsString('Your receipt', $failure->getMessage());
        // A log and a queue write the whole chain.
        self::assertNotInstanceOf(Throwable::class, $failure->getPrevious());
    }

    private static function failureOf(TransportInterface $transport): TransportExceptionInterface
    {
        try {
            $transport->send((new Email())->from('shop@example.org')->to('ana@example.org')->subject('Your receipt')->text('Body'));
        } catch (TransportExceptionInterface $failure) {
            return $failure;
        }

        self::fail('The transport does not send.');
    }

    private static function thatThrows(TransportExceptionInterface $failure): TransportInterface
    {
        return new readonly class($failure) implements TransportInterface {
            public function __construct(private TransportExceptionInterface $failure) {}

            public function __toString(): string
            {
                return 'service://';
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                throw $this->failure;
            }
        };
    }

    /** A program in the place of `sendmail`, which repeats the message in its error. */
    private function dsnOfAProgramThatFails(): string
    {
        return $this->dsnOfAProgram("cat > /dev/null\necho '" . self::THEIRS . "' >&2\nexit 67", '-t');
    }

    private function dsnOfAProgram(string $script, string $option): string
    {
        if (!\function_exists('proc_open') || \DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('It needs proc_open and a shell.');
        }

        if ($this->program === '') {
            $this->program = (string) tempnam(sys_get_temp_dir(), 'mfw-sendmail-');
            file_put_contents($this->program, "#!/bin/sh\n{$script}\n");
            chmod($this->program, 0o700);
        }

        // PHP starts the command in a shell. Without `exec`, the one of Debian waits beside the
        // program with its output open, and the end of the output never arrives.
        return 'sendmail://default?command=' . rawurlencode("exec {$this->program} {$option}");
    }
}
