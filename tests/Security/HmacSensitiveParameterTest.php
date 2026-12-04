<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Security;

use Middag\Framework\Security\Contract\SignatureVerifierInterface;
use Middag\Framework\Security\HmacSignatureVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;
use Symfony\Component\Clock\MockClock;

/**
 * FW-023: the HMAC secret never shows in a stack trace.
 *
 * @internal
 */
#[CoversClass(HmacSignatureVerifier::class)]
final class HmacSensitiveParameterTest extends TestCase
{
    private const string SECRET = 'whsec_super_secret_value';

    /**
     * @param class-string $class
     */
    #[Test]
    #[DataProvider('secretParameters')]
    public function theSecretParameterCarriesSensitiveParameter(string $class, string $method): void
    {
        $parameter = null;

        foreach ((new ReflectionMethod($class, $method))->getParameters() as $candidate) {
            if ('secret' === $candidate->getName()) {
                $parameter = $candidate;
            }
        }

        self::assertNotNull($parameter);
        self::assertCount(1, $parameter->getAttributes(SensitiveParameter::class));
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function secretParameters(): iterable
    {
        foreach ([SignatureVerifierInterface::class, HmacSignatureVerifier::class] as $class) {
            foreach (['computeSignature', 'verify', 'verifyFresh'] as $method) {
                yield "{$class}::{$method}" => [$class, $method];
            }
        }
    }

    #[Test]
    public function aThrowFromInsideVerifyFreshDoesNotLeakTheSecretInTheTrace(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');

        if (false === $previous) {
            self::markTestSkipped('zend.exception_ignore_args cannot be changed here, so trace arguments cannot be inspected.');
        }

        try {
            $verifier = new HmacSignatureVerifier(clock: new MockClock('@1700000000'));
            $boom = static function (int $t, string $b): string {
                throw new RuntimeException('builder failed');
            };

            try {
                $verifier->verifyFresh(self::SECRET, 'body', 'sig', 1_700_000_000, 300, $boom);
                self::fail('The builder was expected to throw.');
            } catch (RuntimeException $e) {
                $frame = null;

                foreach ($e->getTrace() as $candidate) {
                    if ('verifyFresh' === ($candidate['function'] ?? null)) {
                        $frame = $candidate;
                    }
                }

                self::assertNotNull($frame, 'the verifyFresh frame is in the trace');
                self::assertArrayHasKey('args', $frame);
                self::assertInstanceOf(SensitiveParameterValue::class, $frame['args'][0]);
                self::assertStringNotContainsString(self::SECRET, $e->getTraceAsString());
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }
}
