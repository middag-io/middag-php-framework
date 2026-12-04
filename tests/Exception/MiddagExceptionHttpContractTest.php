<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Exception;

use Middag\Framework\Exception\MiddagException;
use Middag\Framework\Exception\MiddagNotFoundException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The root implements Symfony's `HttpExceptionInterface` without extending
 * `HttpException`: the status stays a property of the class, and the error
 * listener reads status and headers of every framework exception.
 *
 * @internal
 */
#[CoversClass(MiddagException::class)]
final class MiddagExceptionHttpContractTest extends TestCase
{
    #[Test]
    public function theRootImplementsTheSymfonyInterface(): void
    {
        $exception = new class('x') extends MiddagException {};

        self::assertInstanceOf(HttpExceptionInterface::class, $exception);
        self::assertSame(RuntimeException::class, get_parent_class(MiddagException::class), 'the root extends RuntimeException, not HttpException');
    }

    #[Test]
    public function statusDefaultsTo500AndHeadersToNone(): void
    {
        $exception = new class('x') extends MiddagException {};

        self::assertSame(500, $exception->getStatusCode());
        self::assertSame([], $exception->getHeaders());
    }

    #[Test]
    public function aSubclassFixesItsStatusAndMayAddHeaders(): void
    {
        $exception = new class('x') extends MiddagException {
            public function getStatusCode(): int
            {
                return 429;
            }

            public function getHeaders(): array
            {
                return ['Retry-After' => '30'];
            }
        };

        self::assertSame(429, $exception->getStatusCode());
        self::assertSame(['Retry-After' => '30'], $exception->getHeaders());
        self::assertSame(404, (new MiddagNotFoundException('n'))->getStatusCode());
    }
}
