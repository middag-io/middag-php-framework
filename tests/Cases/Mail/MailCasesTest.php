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

use Middag\Framework\Tests\Cases\CaseSet;
use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;
use PHPUnit\Framework\Attributes\Test;

/** @internal */
final class MailCasesTest extends CaseTestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->remove();
    }

    /** What m09 has beyond the subject that is not refused by SMTP: it writes no header. */
    #[Test]
    public function aLineBreakInTheSubjectWritesNoHeader(): void
    {
        $sent = $this->send(['subject' => "Hi\r\nBcc: x@other.example"]);

        self::assertSame(['ana@school.example'], $sent['sent']);
        self::assertDoesNotMatchRegularExpression('/^Bcc:/mi', $sent['data']);
    }

    #[Test]
    public function aFailureHasNeitherTheAddressNorTheSubject(): void
    {
        foreach ([['to' => ['nobody@school.example']], ['server' => 'down'], ['server' => 'silent']] as $change) {
            $failed = $this->send($change);

            self::assertStringNotContainsString('school.example', $failed['text']);
            self::assertStringNotContainsString('Your receipt', $failed['text']);
        }
    }

    #[Test]
    public function eachMessageThatIsDroppedLeavesALine(): void
    {
        for ($time = 0; $time < 2; ++$time) {
            $log = (string) $this->send(['server' => 'off'])['log'];

            self::assertStringContainsString('was dropped', $log);
            self::assertStringNotContainsString('ana@school.example', $log);
            self::assertStringNotContainsString('Your receipt', $log);
        }
    }

    /** Over the transport of a host, the case whose answer is another one. */
    public static function cases(): iterable
    {
        yield from parent::cases();

        yield 'm09 ' . MailAdapter::HOST => ['m09', MailAdapter::HOST];
    }

    protected static function paths(): array
    {
        return [MailAdapter::SERVER];
    }

    protected static function set(): string
    {
        return 'mail';
    }

    protected static function known(): array
    {
        return [
            'm02' => new Known(Outcome::Missing, 'The failure reaches the caller, and the next sending goes. No exception says if it is worth to send again.', [1 => ['again']]),
            'm03' => new Known(Outcome::Missing, 'A server that did not answer is the same exception as one that was not there, and no exception says if it is worth to send again.', [1 => ['outcome', 'again']]),
            'm09 server' => new Known(Outcome::Fails, 'In an address it is refused. In the subject, by SMTP, it is not: Symfony encodes it, so it writes no header, and the message goes. Over the transport of a host the three are refused.', [1 => ['error', 'sent']]),
            'm11' => new Known(Outcome::NotHere, 'The limit of files is of the server of a host. SMTP has none.', [1 => ['error', 'sent']]),
            'm12' => new Known(Outcome::Missing, 'A message with only the page goes, and nothing asks for the plain text.', [1 => ['error', 'sent']]),
            'm16' => new Known(Outcome::Missing, 'A message that was taken leaves no line in the log.', [1 => ['log']]),
            'm17' => new Known(Outcome::Fails, 'With the mail off, which is the server `null://null`, the message is dropped and the sending ends as one that was taken. Only the log says it, each time.', [1 => ['outcome', 'code', 'again', 'refused']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): MailAdapter
    {
        $this->project = TemporaryProject::from(__DIR__ . '/App');

        return new MailAdapter($suite, $this->project->directory, $path);
    }

    /**
     * @param array<string, mixed> $change
     *
     * @return array<string, mixed>
     */
    private function send(array $change): array
    {
        $this->project ??= TemporaryProject::from(__DIR__ . '/App');

        return (new MailAdapter(CaseSet::named('mail')->suite, $this->project->directory))
            ->send($change + ['id' => 'receipt-1', 'to' => ['ana@school.example'], 'subject' => 'Your receipt', 'text' => 'Thank you']);
    }
}
