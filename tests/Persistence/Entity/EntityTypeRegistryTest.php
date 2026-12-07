<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence\Entity;

use Middag\Framework\Persistence\Entity\DefaultEntityType;
use Middag\Framework\Persistence\Entity\EntityTypeRegistry;
use Middag\Framework\Tests\Persistence\Fixture\Gadget;
use Middag\Framework\Tests\Persistence\Fixture\Widget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The in-memory entity type registry: lookup of an unknown key and
 * re-registration of a key.
 *
 * @internal
 */
#[CoversClass(EntityTypeRegistry::class)]
final class EntityTypeRegistryTest extends TestCase
{
    #[Test]
    public function getOfAnUnknownKeyThrowsNamingTheKey(): void
    {
        $registry = new EntityTypeRegistry();
        $registry->register(new DefaultEntityType('widget', Widget::class));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Entity type not registered: missing');

        $registry->get('missing');
    }

    #[Test]
    public function hasIsFalseForAnUnknownKey(): void
    {
        $registry = new EntityTypeRegistry();
        self::assertFalse($registry->has('widget'));

        $registry->register(new DefaultEntityType('widget', Widget::class));

        self::assertTrue($registry->has('widget'));
        self::assertFalse($registry->has('gadget'));
    }

    #[Test]
    public function reRegisteringAKeyOverwritesThePriorType(): void
    {
        $registry = new EntityTypeRegistry();
        $first = new DefaultEntityType('thing', Widget::class, 'First');
        $second = new DefaultEntityType('thing', Gadget::class, 'Second');

        $registry->register($first);
        $registry->register($second);

        self::assertSame($second, $registry->get('thing'));
        self::assertSame(Gadget::class, $registry->get('thing')->getEntityClass());
        self::assertSame(['thing' => $second], $registry->all(), 'one entry per key');
    }
}
