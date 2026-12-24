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

use LogicException;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Throwable;
use TypeError;

/**
 * @internal
 */
#[CoversClass(RedactingLogger::class)]
final class RedactingLoggerTest extends TestCase
{
    private false|string $ignoreArgs = false;

    protected function setUp(): void
    {
        // Argument values are in a trace only with this setting off.
        $this->ignoreArgs = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        if ($this->ignoreArgs !== false) {
            ini_set('zend.exception_ignore_args', $this->ignoreArgs);
        }
    }

    #[Test]
    public function theContextIsRedacted(): void
    {
        $inner = $this->collector();
        (new RedactingLogger($inner, new DefaultSecretRedactor()))->error('fixed', ['password' => 'hunter2', 'user' => 'ana']);

        self::assertSame(['password' => '[REDACTED]', 'user' => 'ana'], $inner->records[0]['context']);
    }

    #[Test]
    public function theMessageIsRedacted(): void
    {
        $inner = $this->collector();
        $logger = new RedactingLogger($inner, new DefaultSecretRedactor());

        $logger->error('Uncaught PHP Exception RuntimeException: "connect failed: password=hunter2 token: abc.def" at x.php line 3');
        $logger->error('{"api_key":"k-123","name":"ana"}');
        $logger->error('user=ana page=2');

        self::assertSame('Uncaught PHP Exception RuntimeException: "connect failed: password=[REDACTED] token: [REDACTED]" at x.php line 3', $inner->records[0]['message']);
        self::assertSame('{"api_key":"[REDACTED]","name":"ana"}', $inner->records[1]['message']);
        self::assertSame('user=ana page=2', $inner->records[2]['message'], 'a pair with no sensitive key is left alone');
    }

    #[Test]
    public function aNamespacedClassNameIsNotTakenForAKey(): void
    {
        $inner = $this->collector();
        (new RedactingLogger($inner, new DefaultSecretRedactor()))
            ->notice('Uncaught PHP Exception Middag\Framework\Exception\MiddagAuthenticationException: "Login required" at x.php line 3');

        self::assertStringContainsString('"Login required"', $inner->records[0]['message']);
    }

    #[Test]
    public function theTraceOfTheExceptionAndOfEachPreviousLosesItsArguments(): void
    {
        $exception = $this->failWith('ARGVAL-first');
        // The precondition reads the frames, not the trace string: a production
        // php.ini sets zend.exception_string_param_max_len to 0, which prints
        // every string argument as '...'.
        self::assertContains('ARGVAL-first', $this->argumentsOf($exception), 'precondition: the trace has the argument');
        self::assertContains('ARGVAL-prev', $this->argumentsOf($exception->getPrevious()));

        $inner = $this->collector();
        (new RedactingLogger($inner, new DefaultSecretRedactor()))->critical('boom', ['exception' => $exception]);

        $logged = $inner->records[0]['context']['exception'];
        self::assertSame($exception, $logged, 'the throwable is the same object');
        self::assertInstanceOf(Throwable::class, $logged);

        for ($current = $logged; $current instanceof Throwable; $current = $current->getPrevious()) {
            foreach ($current->getTrace() as $frame) {
                self::assertArrayNotHasKey('args', $frame);
                self::assertArrayHasKey('function', $frame);
            }

            self::assertStringNotContainsString('ARGVAL', $current->getTraceAsString());
        }

        self::assertStringNotContainsString('ARGVAL', (string) $logged);
    }

    #[Test]
    public function anErrorLosesItsArgumentsToo(): void
    {
        $error = null;

        try {
            $this->typeError('ARGVAL-error');
        } catch (TypeError $typeError) {
            $error = $typeError;
        }

        self::assertInstanceOf(TypeError::class, $error);

        $inner = $this->collector();
        (new RedactingLogger($inner, new DefaultSecretRedactor()))->critical('boom', ['exception' => $error]);

        self::assertStringNotContainsString('ARGVAL-error', $error->getTraceAsString());
    }

    #[Test]
    public function withNoInnerLoggerTheRecordIsDropped(): void
    {
        (new RedactingLogger(null, new DefaultSecretRedactor()))->error('dropped', ['password' => 'x']);

        $this->expectNotToPerformAssertions();
    }

    /**
     * @return list<mixed>
     */
    private function argumentsOf(?Throwable $throwable): array
    {
        if (!$throwable instanceof Throwable) {
            return [];
        }

        $arguments = [];

        foreach ($throwable->getTrace() as $frame) {
            foreach ($frame['args'] ?? [] as $argument) {
                $arguments[] = $argument;
            }
        }

        if ([] === $arguments) {
            self::markTestSkipped('zend.exception_ignore_args is on: the trace carries no argument to redact.');
        }

        return $arguments;
    }

    private function failWith(string $argument): RuntimeException
    {
        try {
            $this->throwWithPrevious($argument, 'ARGVAL-prev');
        } catch (RuntimeException $runtimeException) {
            return $runtimeException;
        }

        throw new LogicException('unreachable');
    }

    private function throwWithPrevious(string $argument, string $previousArgument): never
    {
        try {
            $this->throwPrevious($previousArgument);
        } catch (LogicException $logicException) {
            throw new RuntimeException('outer ' . strlen($argument), 0, $logicException);
        }
    }

    private function throwPrevious(string $argument): never
    {
        throw new LogicException('inner ' . strlen($argument));
    }

    private function typeError(string $argument): never
    {
        throw new TypeError('typed ' . strlen($argument));
    }

    /**
     * @return AbstractLogger&object{records: list<array{level: mixed, message: string, context: array<array-key, mixed>}>}
     */
    private function collector(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<array-key, mixed>}> */
            public array $records = [];

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
    }
}
