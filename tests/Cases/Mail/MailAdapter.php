<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Mail;

use LogicException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Mail\RefusedRecipientsException;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Mail\App\src\Services;
use Middag\Framework\Tests\Cases\RunningApplication;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeException;

/**
 * Sends with the mailer that a service of a standalone application receives, to
 * a mail server of the test, by SMTP.
 */
final class MailAdapter
{
    /** The application stays alive as long as its mailer is used. */
    private ?RunningApplication $application = null;

    private readonly Lines $lines;

    /** @param array<string, mixed> $suite */
    public function __construct(private readonly array $suite, private readonly string $folder)
    {
        $this->lines = new Lines();
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function send(array $step): array
    {
        $state = $step['server'] ?? 'up';
        $server = new SmtpServer("{$this->folder}/taken-" . bin2hex(random_bytes(4)), $state);
        $dsn = match ($state) {
            'down' => 'smtp://127.0.0.1:1',
            'off' => 'null://null',
            default => $server->dsn,
        };
        $this->lines->written = [];
        $limit = ini_set('default_socket_timeout', '1');

        try {
            $email = $this->email($step);
            $this->mailer($dsn)->send($email);
            $end = ['outcome' => 'accepted', 'code' => null];
        } catch (MimeException $refusal) {
            return ['error' => 'line_break', 'sent' => $this->received($server), 'text' => $refusal->getMessage()];
        } catch (RefusedRecipientsException $refusal) {
            // With nobody refused, it is a server that did not take the message.
            $end = $refusal->refused === [] ? ['outcome' => 'failed', 'again' => true, 'refused' => [], 'text' => $refusal->getMessage()] : ['outcome' => 'refused', 'refused' => array_map(static fn (Address $address): string => $address->getAddress(), $refusal->refused), 'text' => $refusal->getMessage()];
        } catch (TransportExceptionInterface $failure) {
            if (str_contains($failure->getMessage(), 'CR or LF')) {
                return ['error' => 'line_break', 'sent' => $this->received($server), 'text' => $failure->getMessage()];
            }

            if (str_contains($failure->getMessage(), 'at most one attachment')) {
                return ['error' => 'too_many_files', 'sent' => $this->received($server), 'text' => $failure->getMessage()];
            }

            // One class for a server that was not there and for one that did not answer.
            $end = ['outcome' => 'failed', 'again' => true, 'refused' => [], 'text' => $failure->getMessage()];
        } finally {
            ini_set('default_socket_timeout', (string) $limit);
        }

        $taken = $server->taken();

        return $end + [
            'error' => null,
            'message_id' => $step['id'],
            'sent' => array_merge(...array_column($taken, 'to')),
            'html' => $email->getHtmlBody(),
            'data' => $taken[0]['data'] ?? '',
            'log' => array_values(array_filter($this->lines->written, static fn (string $line): bool => str_contains($line, $step['id'])))[0] ?? null,
        ];
    }

    /** @return list<string> */
    public function lines(): array
    {
        return $this->lines->written;
    }

    /** @param array<string, mixed> $step */
    private function email(array $step): Email
    {
        $email = (new Email())->from($this->suite['sender'])->to(...$step['to'])->subject($step['subject']);
        $email->getHeaders()->addIdHeader('Message-ID', "{$step['id']}@{$this->suite['our_domain']}");

        if (isset($step['text'])) {
            $email->text($step['text']);
        }

        if (isset($step['html'])) {
            // The library has no template: what the product writes is what goes.
            $email->html($step['html']);
        }

        if (isset($step['reply_to'])) {
            $email->replyTo($step['reply_to']);
        }

        for ($file = 0; $file < ($step['files'] ?? 0); ++$file) {
            $email->attach('content', "{$file}.txt");
        }

        return $email;
    }

    /** @return list<string> */
    private function received(SmtpServer $server): array
    {
        return array_merge(...array_column($server->taken(), 'to'));
    }

    private function mailer(string $dsn): MailerInterface
    {
        Services::$received = null;
        $this->application = Applications::start(
            projectDir: $this->folder,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            logger: $this->lines,
            mailerDsn: $dsn,
            rateLimit: null,
        );
        $console = $this->application->console();
        $console->setAutoExit(false);
        $output = new BufferedOutput();
        $console->run(new ArrayInput(['command' => 'services']), $output);

        return Services::$received->mailer ?? throw new LogicException('The service received nothing: ' . $output->fetch());
    }
}
