<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Mail;

use LogicException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Mail\MailerFactory;
use Middag\Framework\Mail\RefusedRecipientsException;
use Middag\Framework\Mail\UnsendableEmailException;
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
 * a mail server of the test, by SMTP; or with the mailer that the library makes
 * over the transport of a host.
 */
final class MailAdapter
{
    public const string SERVER = 'server';

    public const string HOST = 'host';

    /** The application stays alive as long as its mailer is used. */
    private ?RunningApplication $application = null;

    private readonly Lines $lines;

    /** @param array<string, mixed> $suite */
    public function __construct(private readonly array $suite, private readonly string $folder, private readonly string $path = self::SERVER)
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
        $host = new HostTransport();
        $this->lines->written = [];
        $limit = ini_set('default_socket_timeout', '1');

        try {
            $mailer = $this->path === self::HOST ? MailerFactory::over($host) : $this->mailer($dsn);
            $mailer->send($this->email($step));
            $end = ['outcome' => 'accepted', 'code' => null];
        } catch (UnsendableEmailException $refusal) {
            return ['error' => substr($refusal->getErrorCode(), strlen('mail_')), 'sent' => [...$this->received($server), ...$host->to], 'text' => $refusal->getMessage()];
        } catch (MimeException $refusal) {
            return ['error' => 'line_break', 'sent' => [...$this->received($server), ...$host->to], 'text' => $refusal->getMessage()];
        } catch (RefusedRecipientsException $refusal) {
            // The one that says who was refused. No exception says if it is worth to send again.
            $end = ['outcome' => 'refused', 'refused' => array_map(static fn (Address $address): string => $address->getAddress(), $refusal->refused), 'text' => $refusal->getMessage()];
        } catch (TransportExceptionInterface $failure) {
            if (str_contains($failure->getMessage(), 'CR or LF')) {
                return ['error' => 'line_break', 'sent' => [...$this->received($server), ...$host->to], 'text' => $failure->getMessage()];
            }

            if (str_contains($failure->getMessage(), 'at most one attachment')) {
                return ['error' => 'too_many_files', 'sent' => [...$this->received($server), ...$host->to], 'text' => $failure->getMessage()];
            }

            // One class for a server that was not there and for one that did not answer.
            $end = ['outcome' => 'failed', 'refused' => [], 'text' => $failure->getMessage()];
        } finally {
            ini_set('default_socket_timeout', (string) $limit);
        }

        $taken = $server->taken();
        $data = $taken[0]['data'] ?? '';

        return $end + [
            'error' => null,
            // What the server read, also when it did not answer.
            'message_id' => preg_match('/^Message-ID: <(.+)@/mi', $data, $match) === 1 ? $match[1] : null,
            'sent' => [...array_merge(...array_column($taken, 'to')), ...$host->to],
            'data' => $data,
            'log' => $this->told($step, $end['outcome']),
        ];
    }

    /** @return list<string> */
    public function lines(): array
    {
        return $this->lines->written;
    }

    /**
     * The line about this message, in the words of the cases when it says neither to whom nor what.
     *
     * @param array<string, mixed> $step
     */
    private function told(array $step, string $outcome): ?string
    {
        $line = array_values(array_filter($this->lines->written, static fn (string $line): bool => str_contains($line, $step['id'])))[0] ?? null;
        $isQuiet = $line !== null && !str_contains($line, $step['subject']) && array_filter($step['to'], static fn (string $address): bool => str_contains($line, $address)) === [];

        return $isQuiet && $outcome === 'accepted' && !str_contains($line, 'dropped') ? "{$step['id']} accepted " . count($step['to']) : $line;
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
            environment: 'prod',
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
