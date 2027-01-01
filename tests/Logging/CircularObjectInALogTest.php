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

use JsonSerializable;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\Redactor\ThrowableTextRedactor;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * An object that has itself inside: the line says where it begins again.
 *
 * @internal
 */
#[CoversClass(ThrowableTextRedactor::class)]
final class CircularObjectInALogTest extends TestCase
{
    #[Test]
    public function theObjectEndsWhereItBeginsAgainAndItsSecretIsHidden(): void
    {
        $parent = new stdClass();
        $child = new readonly class($parent) implements JsonSerializable {
            public function __construct(private object $parent) {}

            public function jsonSerialize(): array
            {
                return ['token' => 'abc', 'parent' => $this->parent];
            }
        };
        $parent->name = 'one';
        $parent->children = [$child, $child];

        $mark = ['token' => DefaultSecretRedactor::REDACTED, 'parent' => ThrowableTextRedactor::CIRCULAR];
        self::assertSame(['name' => 'one', 'children' => [$mark, $mark]], $this->written($parent));
    }

    #[Test]
    public function aListThatHasItselfInsideTheObjectEndsToo(): void
    {
        $object = new stdClass();
        $object->list = ['n' => 1];
        $object->list['self'] = &$object->list;

        self::assertStringContainsString('"n":1', (string) json_encode($this->written($object)));
    }

    #[Test]
    public function theSameObjectTwiceSideBySideIsNotACircle(): void
    {
        $city = new stdClass();
        $city->name = 'Recife';
        $object = new stdClass();
        [$object->home, $object->work] = [$city, $city];

        self::assertSame($object, $this->written($object));
    }

    private function written(object $object): mixed
    {
        $handler = new TestHandler();
        (new RedactingLogger(new Logger('app', [$handler]), new DefaultSecretRedactor()))->info('kept', ['object' => $object]);

        return $handler->getRecords()[0]->context['object'];
    }
}
