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

use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Logging\NullActorResolver;
use Middag\Framework\Logging\NullOriginResolver;
use Middag\Framework\Logging\Processor\RedactionProcessor;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\Redactor\ThrowableTextRedactor;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;

/**
 * The line that is written, on both ways to a log: the file of a channel
 * ({@see LoggerFactory}) and the logger of the composition
 * ({@see RedactingLogger}). Both hide the same secrets.
 *
 * @internal
 */
#[CoversClass(LoggerFactory::class)]
#[CoversClass(RedactionProcessor::class)]
#[CoversClass(RedactingLogger::class)]
#[CoversClass(ThrowableTextRedactor::class)]
#[CoversClass(DefaultSecretRedactor::class)]
final class LoggedSecretsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/middag_logged_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    #[Test]
    #[DataProvider('secretsInText')]
    public function aSecretInTheMessageIsNotWritten(string $way, string $text, string $expected): void
    {
        $line = $this->write($way, $text, []);

        self::assertStringContainsString($expected, $line);
        self::assertStringNotContainsString('s3cr3t', $line);
    }

    #[Test]
    #[DataProvider('secretsInText')]
    public function aSecretInTheTextOfAFieldIsNotWritten(string $way, string $text, string $expected): void
    {
        $line = $this->write($way, 'fixed', ['note' => $text, 'rows' => [['note' => $text]]]);

        self::assertStringNotContainsString('s3cr3t', $line);
        self::assertSame(['note' => $expected, 'rows' => [['note' => $expected]]], $this->fields($line));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function secretsInText(): iterable
    {
        $texts = [
            'bearer' => ['sent Bearer s3cr3t.def-123 to them', 'sent Bearer [REDACTED] to them'],
            'web token' => ['got eyJhbGciOiJI.s3cr3t.c2ln here', 'got [REDACTED] here'],
            'password in an address' => ['mysql://root:s3cr3t@db.example/app', 'mysql://[REDACTED]@db.example/app'],
            'password pair' => ['failed: password=s3cr3t, retry', 'failed: password=[REDACTED], retry'],
            'json' => ['{"api_key":"s3cr3t","n":2}', '{"api_key":"[REDACTED]","n":2}'],
            'signed address' => ['GET https://files.example/a?sig=s3cr3t%3D&sv=2 failed', 'GET https://files.example/a?[REDACTED] failed'],
            'moodle session key' => ['GET https://lms.example.org/a.php?id=2&sesskey=s3cr3t&x=1 failed', 'GET https://lms.example.org/a.php?[REDACTED] failed'],
            'session names' => ['PHPSESSID=s3cr3t; sessionKey: s3cr3t, sid=s3cr3t', 'PHPSESSID=[REDACTED]; sessionKey: [REDACTED], sid=[REDACTED]'],
            'session and sign in an address' => ['https://a.example/b?session=s3cr3t&sign=s3cr3t&hmac=s3cr3t&design=1', 'https://a.example/b?[REDACTED]'],
            'parameters outside an address' => ['session=s3cr3t&sign=s3cr3t&hmac=s3cr3t&design=1', 'session=[REDACTED]&sign=[REDACTED]&hmac=[REDACTED]&design=1'],
            'session and sign in json' => ['{"session":"s3cr3t","sign":"s3cr3t","n":2}', '{"session":"[REDACTED]","sign":"[REDACTED]","n":2}'],
            'pairs next to a harmless name' => ['Author: Maria, auth=s3cr3t, author_token=s3cr3t, access_token=s3cr3t, token=s3cr3t', 'Author: Maria, auth=[REDACTED], author_token=[REDACTED], access_token=[REDACTED], token=[REDACTED]'],
            'signature with a prefix' => ['GET https://files.example/a?X-Amz-Signature=s3cr3t&v=2 failed', 'GET https://files.example/a?[REDACTED] failed'],
        ];

        foreach (['channel', 'composition'] as $way) {
            foreach ($texts as $name => [$text, $expected]) {
                yield $way . ', ' . $name => [$way, $text, $expected];
            }
        }
    }

    #[Test]
    #[DataProvider('ways')]
    public function theFieldsOfASessionAndOfASignatureAreNotWritten(string $way): void
    {
        $names = ['sessionId', 'session_id', 'SESSION-ID', 'signature', 'X-Hub-Signature-256', 'sig', 'urlSig', 'x_sig', 'SIG', 'URLSig', 'sesskey', 'PHPSESSID', 'sid', 'connect.sid', 'session', 'MoodleSession', 'MoodleSessionprod', 'MOODLESESSION', 'authOrKey', 'sessionKey', 'session_key', 'hmac', 'X-Hmac-Sha256', 'sign', 'X-Sign'];

        self::assertSame(
            array_fill_keys($names, DefaultSecretRedactor::REDACTED),
            $this->fields($this->write($way, 'fixed', array_fill_keys($names, 's3cr3t'))),
        );
    }

    #[Test]
    #[DataProvider('ways')]
    public function theErrorOfTheHttpClientIsWrittenWithoutTheSignatureOfTheAddress(string $way): void
    {
        $response = (new MockHttpClient(new MockResponse('', ['http_code' => 403])))
            ->request('GET', 'https://files.example/a?sig=s3cr3t%3D&sv=2');
        $error = null;

        try {
            $response->getContent();
        } catch (ClientExceptionInterface $clientException) {
            $error = $clientException;
        }

        self::assertNotNull($error);
        self::assertStringContainsString('sig=s3cr3t', $error->getMessage(), 'precondition: the error has the whole address');

        $line = $this->write($way, $error->getMessage(), ['exception' => $error, 'error' => $error->getMessage(), 'url' => $response->getInfo('url')]);

        self::assertStringNotContainsString('s3cr3t', $line);
        self::assertSame(4, substr_count($line, 'https://files.example/a?[REDACTED]'));
    }

    #[Test]
    #[DataProvider('ways')]
    public function whatIsNotASecretIsWrittenAsItCame(string $way): void
    {
        $fields = [
            'note' => 'order 20261223-0042 of 2026-12-23T10:00:00Z in version 2.0.0-rc.37, total 123.45',
            'at' => '/srv/app/src/AuthListener.php:42',
            'trace' => ['TokenStore::read() /srv/app/src/TokenStore.php:7', 'App\Http\AuthListener->run() [internal]:0'],
            'text' => 'Author: Maria; authority: city; max_tokens=4096, total_tokens: 12, token_type=Bearer, authenticated=1',
            'prose' => 'Session: morning, sign: Leo. Session: manhã, inside=1, session_count=3, signed_at=2026',
            'author' => 'ana',
            'authorId' => 7,
            'authenticated' => true,
            'maxTokens' => 4096,
            'prompt_tokens' => 10,
            'token_type' => 'Bearer',
            'inside' => 'yes',
            'session_count' => 3,
            'sign_in_count' => 2,
            'design' => 'blue',
            'assigned' => 'ana',
            'signal' => 15,
            'signed_at' => '2026-12-23',
            'sessions' => 3,
            'total' => 1.5,
            'ok' => true,
            'none' => null,
        ];

        self::assertSame($fields, $this->fields($this->write($way, 'fixed', $fields)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ways(): iterable
    {
        yield 'channel' => ['channel'];

        yield 'composition' => ['composition'];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function write(string $way, string $message, array $context): string
    {
        $this->logger($way)->error($message, $context);

        $files = [...(glob($this->dir . '/*/*/*.log') ?: []), ...(glob($this->dir . '/*.log') ?: [])];
        self::assertCount(1, $files);

        return (string) file_get_contents($files[0]);
    }

    private function logger(string $way): LoggerInterface
    {
        if ($way === 'channel') {
            return (new LoggerFactory($this->dir, new NullActorResolver(), new NullOriginResolver()))->forChannel();
        }

        $handler = new StreamHandler($this->dir . '/app.log');
        $handler->setFormatter(new LineFormatter("%level_name%: %message%%context%\n"));

        return new RedactingLogger(new Logger('app', [$handler]), new DefaultSecretRedactor());
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(string $line): array
    {
        $fields = json_decode(substr($line, (int) strpos($line, 'fixed') + 5), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($fields);

        return $fields;
    }
}
