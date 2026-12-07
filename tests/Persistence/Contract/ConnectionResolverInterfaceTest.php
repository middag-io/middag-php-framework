<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence\Contract;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Persistence\Contract\ConnectionResolverInterface;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\SingleConnectionResolver;
use Middag\Framework\Tests\Persistence\Fixture\GadgetDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A Model asks `ConnectionResolverInterface` for its connection by name, null
 * for the default: the single-connection default answers every name with its
 * one adapter, and a host resolver can answer each name with its own.
 *
 * @internal
 */
#[CoversClass(SingleConnectionResolver::class)]
#[CoversClass(Model::class)]
final class ConnectionResolverInterfaceTest extends TestCase
{
    protected function setUp(): void
    {
        Model::resetSlot();
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function theSingleConnectionResolverAnswersEveryNameWithItsAdapter(): void
    {
        $adapter = GadgetDatabase::create();
        $resolver = new SingleConnectionResolver($adapter);

        self::assertSame($adapter, $resolver->connection());
        self::assertSame($adapter, $resolver->connection('reports'));
    }

    #[Test]
    public function aModelResolvesTheConnectionItsNameSelects(): void
    {
        $default = GadgetDatabase::create();
        $reports = GadgetDatabase::create();
        $resolver = new class($default, $reports) implements ConnectionResolverInterface {
            /** @var list<?string> */
            public array $asked = [];

            public function __construct(private readonly ConnectionAdapterInterface $default, private readonly ConnectionAdapterInterface $reports) {}

            public function connection(?string $name = null): ConnectionAdapterInterface
            {
                $this->asked[] = $name;

                return 'reports' === $name ? $this->reports : $this->default;
            }
        };
        Model::setConnectionResolver($resolver);

        $onDefault = new class extends Model {};
        $onReports = new class extends Model {
            protected ?string $connectionName = 'reports';
        };

        self::assertSame($default, $onDefault->resolveConnection());
        self::assertSame($reports, $onReports->resolveConnection());
        self::assertSame([null, 'reports'], $resolver->asked);
    }

    #[Test]
    public function setConnectionWiresTheSingleConnectionResolver(): void
    {
        $adapter = GadgetDatabase::create();
        Model::setConnection($adapter);

        self::assertSame($adapter, (new class extends Model {
            protected ?string $connectionName = 'anything';
        })->resolveConnection());
    }
}
