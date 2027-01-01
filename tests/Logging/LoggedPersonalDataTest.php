<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Logging;

use InvalidArgumentException;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\Redactor\SecretTextRedactor;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The data of a person that the log hides: the e-mail and the phone by the name
 * of the field, and a document by what the application says about it.
 *
 * @internal
 */
#[CoversClass(DefaultSecretRedactor::class)]
#[CoversClass(SecretTextRedactor::class)]
#[CoversClass(RedactingLogger::class)]
final class LoggedPersonalDataTest extends TestCase
{
    #[Test]
    public function theEmailAndThePhoneAreHiddenByTheNameOfTheField(): void
    {
        $names = ['email', 'EMAIL', 'e-mail', 'E_Mail', 'eMail', 'userEmail', 'user_e_mail', 'emails', 'phone', 'phone_number', 'cellPhone', 'telephone', 'telefone', 'telefono_fijo', 'celular', 'userCelular', 'whatsapp', 'msisdn', 'mobile', 'user_mobile', 'mobileNumber', 'movil', 'tel', 'homeTel', 'cel', 'fone', 'fax'];

        self::assertSame(
            ['person' => array_fill_keys($names, DefaultSecretRedactor::REDACTED), 'personId' => 'p-7'],
            $this->fields(new DefaultSecretRedactor(), ['person' => array_fill_keys($names, 'x'), 'personId' => 'p-7']),
        );
    }

    #[Test]
    public function aNameThatOnlyLooksLikeOneStaysReadable(): void
    {
        $fields = ['template_mail' => 'welcome', 'mail' => 'queued', 'mailer' => 'smtp', 'document' => 'contract.pdf', 'automobile' => 'car', 'mobile_app_version' => '2.1', 'hotel' => 'Central', 'excel' => 'list.xlsx', 'cancel' => 'no', 'telemetry' => 'on'];

        self::assertSame($fields, $this->fields(new DefaultSecretRedactor(), $fields));
    }

    #[Test]
    #[DataProvider('texts')]
    public function theyAreHiddenBesideTheirNameInAText(string $text, string $expected): void
    {
        self::assertSame($expected, (new SecretTextRedactor(new DefaultSecretRedactor()))->redact($text));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        yield 'pair' => ['refused: email=ana@example.org, retry', 'refused: email=[REDACTED], retry'];

        yield 'e-mail' => ['E-mail: ana@example.org', 'E-mail: [REDACTED]'];

        yield 'json' => ['{"email":"ana@example.org","phone":"+55 11 5550-1234","n":2}', '{"email":"[REDACTED]","phone":"[REDACTED]","n":2}'];

        yield 'phone in groups' => ['phone: +55 11 5550-1234, retry', 'phone: [REDACTED], retry'];

        yield 'phone with an area code' => ['phone=(11) 5550 1234; n=2', 'phone=[REDACTED]; n=2'];

        yield 'phone in Portuguese' => ['celular: (11) 5550 1234, retry', 'celular: [REDACTED], retry'];

        yield 'card in groups' => ['card_number: 4111 1111 1111 1111.', 'card_number: [REDACTED].'];

        yield 'a counter before a number' => ['max_tokens: 4096 20 times', 'max_tokens: 4096 20 times'];
    }

    #[Test]
    public function theLibraryNamesNoDocument(): void
    {
        $fields = ['member_card' => '123-4567', 'note' => 'code 123-4567 and 987-6543'];

        self::assertSame($fields, $this->fields(new DefaultSecretRedactor(), $fields));
    }

    #[Test]
    public function aDocumentThatTheApplicationNamesIsHiddenByItsNameAndByItsPattern(): void
    {
        $handler = new TestHandler();
        $logger = new RedactingLogger(new Logger('app', [$handler]), new DefaultSecretRedactor(['member_card'], ['/\b\d{3}-\d{4}\b/']));

        $logger->info('card 123-4567 refused', [
            'member_card' => '12345',
            'rows' => [['note' => 'code 123-4567 and 987-6543']],
            'exception' => new RuntimeException('no card 123-4567'),
        ]);

        $record = $handler->getRecords()[0];
        self::assertSame('card [REDACTED] refused', $record->message);
        self::assertSame(DefaultSecretRedactor::REDACTED, $record->context['member_card']);
        self::assertSame([['note' => 'code [REDACTED] and [REDACTED]']], $record->context['rows']);
        self::assertInstanceOf(RuntimeException::class, $record->context['exception']);
        self::assertSame('no card [REDACTED]', $record->context['exception']->getMessage());
    }

    #[Test]
    public function aPatternNeverUncoversTheRestOfASecret(): void
    {
        $redactor = new SecretTextRedactor(new DefaultSecretRedactor([], ['/\b\d{3}-\d{4}\b/', '/x*/']));

        self::assertSame('password=[REDACTED], ok', $redactor->redact('password=123-4567.rest, ok'));
    }

    #[Test]
    public function aPatternThatIsNotARegularExpressionIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"\d{3}(" of the redactor is not a regular expression');

        new DefaultSecretRedactor([], ['\d{3}(']);
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<array-key, mixed>
     */
    private function fields(DefaultSecretRedactor $redactor, array $fields): array
    {
        $handler = new TestHandler();
        (new RedactingLogger(new Logger('app', [$handler]), $redactor))->info('fixed', $fields);

        return $handler->getRecords()[0]->context;
    }
}
