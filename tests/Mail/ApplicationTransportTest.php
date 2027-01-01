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

use InvalidArgumentException;
use Middag\Framework\Kernel\Container\ApplicationMailPass;
use Middag\Framework\Mail\MailDestination;
use Middag\Framework\Mail\MailerFactory;
use Middag\Framework\Mail\Transport\ApplicationTransport;
use Middag\Framework\Mail\UnsendableEmailException;
use Middag\Framework\Tests\Mail\Support\RecordingHostTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * What holds for every e-mail of the application, over the transport of a host.
 *
 * @internal
 */
#[CoversClass(ApplicationTransport::class)]
#[CoversClass(ApplicationMailPass::class)]
#[CoversClass(MailDestination::class)]
#[CoversClass(UnsendableEmailException::class)]
final class ApplicationTransportTest extends TestCase
{
    /** @var array<class-string, object> what the host binds, by id */
    private static array $bound = [];

    private RecordingHostTransport $host;

    /** @var list<string> */
    private array $lines = [];

    protected function setUp(): void
    {
        $this->host = new RecordingHostTransport();
    }

    #[Test]
    public function aHostThatDeclaresNothingIsAProductionAndTheMessageLeavesOneLine(): void
    {
        $email = $this->email()->cc('rui@example.org');
        $email->getHeaders()->addIdHeader('Message-ID', 'receipt-1@example.org');

        $this->transport(null)->send($email);

        self::assertSame(['ana@example.org', 'rui@example.org'], $this->people());
        self::assertSame(['info An e-mail was accepted. Message receipt-1@example.org, for 2 recipient(s).'], $this->lines);
    }

    #[Test]
    public function aMessageWithNoIdLeavesWithTheOneOfTheLine(): void
    {
        $email = $this->email();
        $this->transport(null)->send($email);

        $id = $this->host->delivered[0]->getHeaders()->get('Message-ID')?->getBodyAsString() ?? '';
        self::assertMatchesRegularExpression('/^<\S+>$/', $id);
        self::assertStringContainsString(trim($id, '<>'), $this->lines[0]);
        self::assertFalse($email->getHeaders()->has('Message-ID'), 'The message of the caller is not changed.');
    }

    #[Test]
    public function outOfProductionEveryMessageGoesToTheDeclaredAddressOnly(): void
    {
        $email = $this->email()->cc('rui@example.org')->bcc('eva@example.org');

        $this->transport(MailDestination::only('team@example.net'))->send($email);

        self::assertSame(['team@example.net'], $this->people());
        self::assertStringNotContainsString('example.org>', $this->host->delivered[0]->getHeaders()->get('To')?->toString() ?? '');
        self::assertFalse($this->host->delivered[0]->getHeaders()->has('Cc'));
        self::assertFalse($this->host->delivered[0]->getHeaders()->has('Bcc'));
        self::assertSame('ana@example.org', $email->getTo()[0]->getAddress());
        self::assertStringContainsString('for 1 recipient(s)', $this->lines[0]);
    }

    #[Test]
    public function outOfProductionWithNoAddressNothingLeavesAndTheLogSaysIt(): void
    {
        self::assertNull($this->transport(MailDestination::only(null))->send($this->email()));

        self::assertSame([], $this->host->delivered);
        self::assertCount(1, $this->lines);
        self::assertStringStartsWith('warning An e-mail was not sent', $this->lines[0]);
        self::assertStringNotContainsString('ana@', $this->lines[0]);
        self::assertStringNotContainsString('receipt', $this->lines[0]);
    }

    #[Test]
    public function aTransportThatSendsNothingTellsItByItself(): void
    {
        $transport = $this->transport(MailDestination::only(null), MailerFactory::transport(logger: $this->logger()));

        self::assertNotNull($transport->send($this->email()));
        self::assertCount(1, $this->lines);
        self::assertStringContainsString('dropped', $this->lines[0]);
    }

    #[Test]
    #[DataProvider('unsendable')]
    public function aMessageWrittenWrongIsRefusedBeforeItLeaves(Email $email, string $code): void
    {
        foreach ([null, MailDestination::only(null)] as $destination) {
            try {
                $this->transport($destination)->send($email);
                self::fail('It was sent.');
            } catch (UnsendableEmailException $refusal) {
                self::assertSame($code, $refusal->getErrorCode());
                self::assertNotInstanceOf(TransportExceptionInterface::class, $refusal);
                self::assertStringNotContainsString('eva@', $refusal->getMessage());
            }
        }

        self::assertSame([], $this->host->delivered);
        self::assertSame([], $this->lines);
    }

    /**
     * @return iterable<string, array{Email, string}>
     */
    public static function unsendable(): iterable
    {
        $email = static fn (): Email => (new Email())->from('desk@example.org')->to('ana@example.org')->subject('Receipt');

        yield 'a carriage return alone in the subject' => [$email()->subject("Hi\rBcc: eva@example.org")->text('x'), UnsendableEmailException::LINE_BREAK];

        yield 'a line break in the subject' => [$email()->subject("Hi\r\nBcc: eva@example.org")->text('x'), UnsendableEmailException::LINE_BREAK];

        yield 'only a line feed' => [$email()->subject("Hi\nx")->text('x'), UnsendableEmailException::LINE_BREAK];

        yield 'a page with no text' => [$email()->html('<p>Hi</p>'), UnsendableEmailException::TEXT_REQUIRED];

        yield 'a page with an empty text' => [$email()->html('<p>Hi</p>')->text(' '), UnsendableEmailException::TEXT_REQUIRED];
    }

    #[Test]
    public function aPageWithItsTextAndAFileAloneAreSent(): void
    {
        $this->transport(null)->send($this->email()->html('<p>Hi</p>'));
        $this->transport(null)->send($this->email()->text(null)->attach('x', 'x.txt'));

        self::assertCount(2, $this->host->delivered);
    }

    #[Test]
    public function whatIsNotAnAddressIsRefusedWithoutBeingRepeated(): void
    {
        self::assertNull(MailDestination::only(' ')->safe);

        try {
            MailDestination::only('team at example');
            self::fail('It was accepted.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertStringNotContainsString('team at', $invalidArgumentException->getMessage());
            self::assertStringContainsString('mailSafeAddress', $invalidArgumentException->getMessage());
        }
    }

    /**
     * @param class-string $id
     */
    public static function bound(string $id): object
    {
        return self::$bound[$id];
    }

    private function email(): Email
    {
        return (new Email())->from('desk@example.org')->to('ana@example.org')->subject('Your receipt')->text('Thank you');
    }

    /**
     * @return list<string>
     */
    private function people(): array
    {
        self::assertCount(1, $this->host->delivered);
        $email = $this->host->delivered[0];

        return array_map(static fn (Address $address): string => $address->getAddress(), [...$email->getTo(), ...$email->getCc(), ...$email->getBcc()]);
    }

    private function transport(?MailDestination $destination, ?TransportInterface $bound = null): TransportInterface
    {
        $container = new ContainerBuilder();
        self::$bound = [TransportInterface::class => $bound ?? $this->host, LoggerInterface::class => $this->logger()] + ($destination instanceof MailDestination ? [MailDestination::class => $destination] : []);

        foreach (array_keys(self::$bound) as $id) {
            $container->register($id, $id)->setFactory([self::class, 'bound'])->setArguments([$id])->setPublic(true);
        }

        $container->addCompilerPass(new ApplicationMailPass());
        $container->compile();

        $transport = $container->get(TransportInterface::class);
        self::assertInstanceOf(ApplicationTransport::class, $transport);

        return $transport;
    }

    private function logger(): LoggerInterface
    {
        return new class($this->lines) extends AbstractLogger {
            /** @param list<string> $lines */
            public function __construct(private array &$lines) {}

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->lines[] = $level . ' ' . strtr((string) $message, array_combine(array_map(static fn (string $key): string => "{{$key}}", array_keys($context)), array_map(strval(...), $context)));
            }
        };
    }
}
