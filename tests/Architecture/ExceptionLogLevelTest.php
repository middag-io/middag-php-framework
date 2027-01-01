<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Architecture;

use Middag\Framework\Exception\MiddagException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;
use Symfony\Component\HttpKernel\Attribute\WithLogLevel;

/**
 * FW-010 "Log: one line, level from the class": every concrete exception in
 * `src/` resolves to a declared `#[WithLogLevel]` (on the class or the
 * nearest parent, as Symfony's ErrorListener reads it), a 5xx never below
 * `error`, a 4xx below `error`, and no subclass carries `#[WithHttpStatus]`
 * (ErrorListener skips it for an HttpExceptionInterface).
 *
 * @internal
 */
final class ExceptionLogLevelTest extends TestCase
{
    /** PSR-3 levels, most severe first. */
    private const array SEVERITY = [
        LogLevel::EMERGENCY, LogLevel::ALERT, LogLevel::CRITICAL, LogLevel::ERROR,
        LogLevel::WARNING, LogLevel::NOTICE, LogLevel::INFO, LogLevel::DEBUG,
    ];

    #[Test]
    public function everyConcreteExceptionResolvesToADeclaredLevelThatFitsItsStatus(): void
    {
        $classes = $this->exceptionClasses();
        self::assertGreaterThan(10, count($classes), 'the scan is broken');

        $offenders = [];

        foreach ($classes as $class) {
            $reflection = new ReflectionClass($class);

            if ($reflection->getAttributes(WithHttpStatus::class) !== []) {
                $offenders[] = $class . ': #[WithHttpStatus] is ignored on an HttpExceptionInterface';
            }

            if ($reflection->isAbstract()) {
                continue;
            }

            $level = $this->declaredLevel($reflection);

            if ($level === null) {
                $offenders[] = $class . ': no #[WithLogLevel] on the class or a parent';

                continue;
            }

            /** @var MiddagException $instance */
            $instance = $reflection->newInstanceWithoutConstructor();
            $status = $instance->getStatusCode();
            $atLeastError = array_search($level, self::SEVERITY, true) <= array_search(LogLevel::ERROR, self::SEVERITY, true);

            if ($status >= 500 && !$atLeastError) {
                $offenders[] = sprintf('%s: status %d logs at %s, below error', $class, $status, $level);
            }

            if ($status < 500 && $atLeastError) {
                $offenders[] = sprintf('%s: status %d logs at %s, a refusal must log below error', $class, $status, $level);
            }
        }

        self::assertSame([], $offenders, implode("\n", $offenders));
    }

    #[Test]
    public function theTableOfTheRecordIsWhatTheClassesDeclare(): void
    {
        $expected = [
            'MiddagException' => LogLevel::ERROR,
            'MiddagInfrastructureException' => LogLevel::ERROR,
            'MiddagPersistenceException' => LogLevel::ERROR,
            'MiddagLifecycleViolationException' => LogLevel::ERROR,
            'MiddagDomainException' => LogLevel::INFO,
            'MiddagConflictException' => LogLevel::INFO,
            'MiddagDuplicateRecordException' => LogLevel::ERROR,
            'MiddagNotFoundException' => LogLevel::INFO,
            'MiddagValidationException' => LogLevel::INFO,
            'MiddagAuthenticationException' => LogLevel::NOTICE,
            'MiddagAuthorizationException' => LogLevel::NOTICE,
            'MiddagCsrfTokenMismatchException' => LogLevel::WARNING,
        ];

        foreach ($expected as $short => $level) {
            self::assertSame($level, $this->declaredLevel(new ReflectionClass('Middag\Framework\Exception\\' . $short)), $short);
        }
    }

    /**
     * @param ReflectionClass<object> $class
     */
    private function declaredLevel(ReflectionClass $class): ?string
    {
        do {
            $attributes = $class->getAttributes(WithLogLevel::class);

            if ($attributes !== []) {
                return $attributes[0]->newInstance()->level;
            }

            $class = $class->getParentClass();
        } while ($class !== false);

        return null;
    }

    /**
     * @return list<class-string>
     */
    private function exceptionClasses(): array
    {
        $src = dirname(__DIR__, 2) . '/src';
        $classes = [];

        /** @var iterable<string, SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $path => $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            $class = 'Middag\Framework\\' . str_replace('/', '\\', substr($path, strlen($src) + 1, -4));

            if (class_exists($class) && ($class === MiddagException::class || is_subclass_of($class, MiddagException::class))) {
                $classes[] = $class;
            }
        }

        return $classes;
    }
}
