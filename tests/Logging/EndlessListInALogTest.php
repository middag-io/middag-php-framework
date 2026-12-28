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
use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Logging\Processor\RedactionProcessor;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\Redactor\EndlessList;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A list that contains itself, by a reference, walked without an end: the process
 * that logged it died for lack of memory.
 *
 * @internal
 */
#[CoversClass(EndlessList::class)]
#[CoversClass(DefaultSecretRedactor::class)]
#[CoversClass(RedactingLogger::class)]
#[CoversClass(RedactionProcessor::class)]
final class EndlessListInALogTest extends TestCase
{
    #[Test]
    public function theLineIsWrittenAndTheListEndsWhereItBeginsAgain(): void
    {
        $inner = ['token' => 'abc', 'n' => 1];
        $inner['self'] = &$inner;
        $context = ['order' => 7, 'list' => $inner];
        $expected = ['token' => DefaultSecretRedactor::REDACTED, 'n' => 1, 'self' => EndlessList::MARKER];
        $handler = new TestHandler();

        (new RedactingLogger(new Logger('app', [$handler]), new DefaultSecretRedactor()))->error('refused', $context);

        $written = $handler->getRecords()[0]->context;
        self::assertSame(7, $written['order']);
        self::assertSame($expected, $written['list']['self'] ?? null);

        $record = (new RedactionProcessor(new DefaultSecretRedactor()))(new LogRecord(new DateTimeImmutable(), 'app', Level::Error, 'refused', $context));
        self::assertSame($written, $record->context);
    }

    #[Test]
    public function aRedactorOfTheApplicationNeverReceivesOne(): void
    {
        $list = ['n' => 1];
        $list['self'] = &$list;
        $redactor = new class implements SecretRedactorInterface {
            public function redact(array $context): array
            {
                array_walk_recursive($context, static function (mixed &$value): void {
                    $value = '*';
                });

                return $context;
            }
        };
        $handler = new TestHandler();

        (new RedactingLogger(new Logger('app', [$handler]), $redactor))->error('refused', $list);

        self::assertSame(['n' => '*', 'self' => ['n' => '*', 'self' => '*']], $handler->getRecords()[0]->context);
        self::assertSame(1, $list['n'], 'the list of the caller is not changed');
    }

    #[Test]
    public function theSameListTwiceSideBySideIsWrittenTwice(): void
    {
        $address = ['city' => 'Recife'];
        $fields = ['home' => &$address, 'work' => &$address];

        self::assertSame(['home' => ['city' => 'Recife'], 'work' => ['city' => 'Recife']], EndlessList::end($fields));
    }
}
