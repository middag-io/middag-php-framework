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

use Error;
use LogicException;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\Redactor\ThrowableTextRedactor;
use Middag\Framework\Tests\Logging\Fixture\ReadonlyDetailException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Throwable;

/**
 * @internal
 */
#[CoversClass(ThrowableTextRedactor::class)]
#[CoversClass(RedactingLogger::class)]
final class ThrowableTextRedactorTest extends TestCase
{
    #[Test]
    public function aThrowableWithNoSecretIsTheSameObject(): void
    {
        $exception = new RuntimeException('the course is closed', 0, new Error('no seats'));

        self::assertSame($exception, $this->redactor()->redact($exception));
    }

    #[Test]
    public function theCopyKeepsEverythingButTheSecret(): void
    {
        $exception = new ReadonlyDetailException('kept', 'refused: token=abc123');

        $logged = $this->redactor()->redact($exception);

        self::assertInstanceOf(ReadonlyDetailException::class, $logged);
        self::assertNotSame($exception, $logged);
        self::assertSame('refused: token=[REDACTED]', $logged->getMessage());
        self::assertSame(['kept', 42, $exception->getFile(), $exception->getLine(), $exception->getTrace()], [$logged->detail, $logged->getCode(), $logged->getFile(), $logged->getLine(), $logged->getTrace()]);
        self::assertSame('refused: token=abc123', $exception->getMessage());
    }

    #[Test]
    public function aSecretInACauseIsRedactedToo(): void
    {
        $exception = new RuntimeException('could not connect', 7, new Error('mysql://root:hunter2@db.example/t', 3, new RuntimeException('first')));

        $logged = $this->redactor()->redact($exception);

        self::assertStringNotContainsString('hunter2', (string) $logged);
        self::assertSame(['could not connect', 7], [$logged->getMessage(), $logged->getCode()]);
        self::assertInstanceOf(Error::class, $logged->getPrevious());
        self::assertSame('first', $logged->getPrevious()->getPrevious()?->getMessage());
        self::assertStringContainsString('hunter2', (string) $exception);
    }

    #[Test]
    public function theLoggerBehindTheRedactingOneNeverGetsTheSecret(): void
    {
        $inner = new class extends AbstractLogger {
            public string $text = '';

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                array_walk_recursive($context, function (mixed $value): void {
                    $this->text .= $value instanceof Throwable ? (string) $value : '';
                });
            }
        };
        $exception = new RuntimeException('refused: password=hunter2');

        (new RedactingLogger($inner, new DefaultSecretRedactor()))->error('boom', ['exception' => $exception, 'nested' => ['cause' => $exception]]);

        self::assertStringContainsString('refused: password=[REDACTED]', $inner->text);
        self::assertStringNotContainsString('hunter2', $inner->text);
    }

    #[Test]
    public function anAddressAndAPhoneLeaveEachMessageAndWhatAnObjectSaysOfItself(): void
    {
        $object = new class implements Stringable {
            public function __toString(): string
            {
                return 'the order of ana@example.org';
            }
        };
        $context = $this->redactor()->redactContext([
            'exception' => new RuntimeException('ana@example.org did not answer', 0, new LogicException('nor did +351 912 345 678')),
            'order' => $object,
        ]);
        $exception = $context['exception'];

        self::assertInstanceOf(RuntimeException::class, $exception);
        self::assertSame('[REDACTED] did not answer', $exception->getMessage());
        self::assertSame('nor did [REDACTED]', $exception->getPrevious()?->getMessage());
        self::assertSame('the order of [REDACTED]', $context['order']);
    }

    private function redactor(): ThrowableTextRedactor
    {
        return new ThrowableTextRedactor(new DefaultSecretRedactor());
    }
}
