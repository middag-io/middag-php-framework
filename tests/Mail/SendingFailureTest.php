<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Mail;

use Middag\Framework\Mail\MailerFactory;
use Middag\Framework\Mail\Transport\OwnFailureTransport;
use Middag\Framework\Mail\Transport\SendingFailure;
use PHPUnit\Framework\Attributes\CoversClass;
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
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Throwable;

/**
 * The text of an error of sending is ours, whatever transport sends.
 *
 * @internal
 */
#[CoversClass(SendingFailure::class)]
#[CoversClass(OwnFailureTransport::class)]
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
        if (!\function_exists('proc_open') || \DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('It needs proc_open and a shell.');
        }

        if ($this->program === '') {
            $this->program = (string) tempnam(sys_get_temp_dir(), 'mfw-sendmail-');
            file_put_contents($this->program, "#!/bin/sh\ncat > /dev/null\necho '" . self::THEIRS . "' >&2\nexit 67\n");
            chmod($this->program, 0o700);
        }

        return 'sendmail://default?command=' . rawurlencode($this->program . ' -t');
    }
}
