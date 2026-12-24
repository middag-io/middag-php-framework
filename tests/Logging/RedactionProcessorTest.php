<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Logging;

use DateTimeImmutable;
use Middag\Framework\Logging\Processor\RedactionProcessor;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 */
#[CoversClass(RedactionProcessor::class)]
#[CoversClass(DefaultSecretRedactor::class)]
final class RedactionProcessorTest extends TestCase
{
    public function testRedactsKnownSensitiveKeysCaseInsensitiveAndNested(): void
    {
        $redactor = new DefaultSecretRedactor();

        $clean = $redactor->redact([
            'user' => 'jdoe',
            'password' => 'hunter2',
            'API_KEY' => 'abc',
            'payload' => [
                'authorizationHeader' => 'Bearer xyz',
                'amount' => 100,
            ],
        ]);

        self::assertSame('jdoe', $clean['user']);
        self::assertSame(DefaultSecretRedactor::REDACTED, $clean['password']);
        self::assertSame(DefaultSecretRedactor::REDACTED, $clean['API_KEY']);
        self::assertSame(DefaultSecretRedactor::REDACTED, $clean['payload']['authorizationHeader']);
        self::assertSame(100, $clean['payload']['amount']);
    }

    public function testAdditionalKeysExtendTheDefaultList(): void
    {
        $redactor = new DefaultSecretRedactor(['pin']);

        $clean = $redactor->redact(['pin' => '1234', 'token' => 't']);

        self::assertSame(DefaultSecretRedactor::REDACTED, $clean['pin']);
        self::assertSame(DefaultSecretRedactor::REDACTED, $clean['token']);
    }

    public function testAKeyOfTheProjectIsRedactedAlsoInAWordThatIsHarmlessByDefault(): void
    {
        $input = ['author' => 'ana', 'max_tokens' => 5];

        self::assertSame($input, (new DefaultSecretRedactor())->redact($input));
        self::assertSame(array_fill_keys(array_keys($input), DefaultSecretRedactor::REDACTED), (new DefaultSecretRedactor(['author', 'tokens']))->redact($input));
    }

    public function testOnlyTheNumberOfACounterOfTokensIsHarmless(): void
    {
        $clean = (new DefaultSecretRedactor())->redact(['max_tokens' => 'abc', 'input_tokens' => ['abc'], 'tokenCount' => 3, 'authorization_code' => 'x', 'authorised' => 'x']);

        self::assertSame(array_fill_keys(array_keys($clean), DefaultSecretRedactor::REDACTED), $clean);
    }

    public function testCookiesAndTwoWordKeysAreRedactedInAnySpelling(): void
    {
        $input = ['Cookie' => 'sid=1', 'set-cookie' => 'sid=1', 'privateKey' => 'k', 'PRIVATE-KEY' => 'k', 'API-KEY' => 'k', 'x-api-key' => 'k', 'cardNumber' => '1', 'pinCode' => '9'];

        $clean = (new DefaultSecretRedactor(['pin_code']))->redact($input);

        self::assertSame(array_fill_keys(array_keys($input), DefaultSecretRedactor::REDACTED), $clean);
    }

    public function testJoiningTheWordsOfAKeyFindsNoSecretThatIsNotThere(): void
    {
        $input = ['class_name' => 'Course', 'process_number' => 12, 'keyboard' => 'abnt', 'key' => 'course.title'];

        self::assertSame($input, (new DefaultSecretRedactor())->redact($input));
    }

    public function testTheMessageOfAnExceptionInTheContextIsRedacted(): void
    {
        $exception = new RuntimeException('refused: password=hunter2');
        $record = new LogRecord(new DateTimeImmutable(), 'core/system', Level::Error, 'boom', ['exception' => $exception]);

        $logged = (new RedactionProcessor(new DefaultSecretRedactor()))($record)->context['exception'];

        self::assertInstanceOf(RuntimeException::class, $logged);
        self::assertStringNotContainsString('hunter2', (string) $logged);
        self::assertSame('refused: password=hunter2', $exception->getMessage(), 'The one of the application is not changed.');
    }

    public function testRedactIsPureAndLeavesInputUntouched(): void
    {
        $redactor = new DefaultSecretRedactor();
        $input = ['password' => 'secret'];

        $redactor->redact($input);

        self::assertSame('secret', $input['password'], 'input array must not be mutated');
    }

    public function testProcessorRewritesOnlyTheContext(): void
    {
        $processor = new RedactionProcessor(new DefaultSecretRedactor());

        $record = new LogRecord(
            new DateTimeImmutable(),
            'core/system',
            Level::Info,
            'login attempt',
            ['user' => 'jdoe', 'password' => 'hunter2'],
            ['origin' => 'cli'],
        );

        $out = $processor($record);

        self::assertSame('jdoe', $out->context['user']);
        self::assertSame(DefaultSecretRedactor::REDACTED, $out->context['password']);
        self::assertSame('login attempt', $out->message);
        self::assertSame(['origin' => 'cli'], $out->extra);
    }
}
