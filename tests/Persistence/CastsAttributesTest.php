<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence;

use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Contract\CastsAttributes;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Persistence\Fixture\CurrencyMoney;
use Middag\Framework\Tests\Persistence\Fixture\CurrencyMoneyCast;
use Middag\Framework\Tests\Persistence\Fixture\Money;
use Middag\Framework\Tests\Persistence\Fixture\MoneyCast;
use Middag\Framework\Tests\Persistence\Fixture\PrefixCast;
use Middag\Framework\Tests\Persistence\Fixture\Product;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionMethod;
use ReflectionParameter;
use RuntimeException;

/**
 * `CastsAttributes` (FW-013): Laravel's signature, called for null and for an
 * absent key, `set()` at assignment, an array return over several columns, and
 * the container or `new` instantiation with the per-class cache.
 *
 * @internal
 */
#[CoversClass(Model::class)]
final class CastsAttributesTest extends TestCase
{
    protected function setUp(): void
    {
        CurrencyMoneyCast::$calls = [];
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function theContractHasLaravelsSignature(): void
    {
        $get = new ReflectionMethod(CastsAttributes::class, 'get');
        $set = new ReflectionMethod(CastsAttributes::class, 'set');

        foreach ([$get, $set] as $method) {
            self::assertSame(
                ['model', 'key', 'value', 'attributes'],
                array_map(static fn (ReflectionParameter $p): string => $p->getName(), $method->getParameters()),
            );
            self::assertSame(Model::class, (string) $method->getParameters()[0]->getType());
            self::assertSame('array', (string) $method->getParameters()[3]->getType());
        }

        self::assertFalse(interface_exists('Middag\Framework\Persistence\Contract\CastInterface'), 'the poor contract goes, with no alias');
    }

    #[Test]
    public function customCastTransformsStoredValueToPhpOnRead(): void
    {
        $model = $this->withCast(['price' => MoneyCast::class]);
        $model->setAttribute('price', new Money(1500));

        self::assertSame(['price' => 1500], $model->getAttributes(), 'the attributes hold the stored form');
        $value = $model->getAttribute('price');
        self::assertInstanceOf(Money::class, $value);
        self::assertSame(1500, $value->cents);
    }

    #[Test]
    public function builtinCastsKeepWorkingAlongsideACustomCast(): void
    {
        $model = $this->withCast(['price' => MoneyCast::class, 'qty' => 'int', 'meta' => 'json']);

        $model->setAttribute('qty', '7');
        $model->setAttribute('meta', '{"a":1}');

        self::assertSame(7, $model->getAttribute('qty'));
        self::assertSame(['a' => 1], $model->getAttribute('meta'));
    }

    #[Test]
    public function theCastIsCalledWithNullOnReadAndOnWrite(): void
    {
        $model = $this->withCast(['money' => CurrencyMoneyCast::class]);

        $model->setAttribute('money', null);
        self::assertSame(['method' => 'set', 'key' => 'money', 'value' => null], CurrencyMoneyCast::$calls[0]);
        self::assertSame(['amount' => null, 'currency' => null], $model->getAttributes());

        self::assertNull($model->getAttribute('money'));
        self::assertSame(['method' => 'get', 'key' => 'money', 'value' => null], CurrencyMoneyCast::$calls[1]);
    }

    #[Test]
    public function theCastIsCalledForAKeyThatIsNotInTheAttributes(): void
    {
        $model = $this->withCast(['money' => CurrencyMoneyCast::class]);
        $model->setAttribute('amount', 500);
        $model->setAttribute('currency', 'BRL');

        self::assertArrayNotHasKey('money', $model->getAttributes());

        $money = $model->getAttribute('money');
        self::assertEquals(new CurrencyMoney(500, 'BRL'), $money);
        self::assertSame('get', CurrencyMoneyCast::$calls[0]['method']);
        self::assertNull(CurrencyMoneyCast::$calls[0]['value'], 'an absent key reaches the cast as null');
        self::assertEquals($money, $model->money, 'the magic getter goes the same way');
        self::assertTrue(isset($model->money));
    }

    #[Test]
    public function setRunsAtAssignment(): void
    {
        $model = $this->withCast(['money' => CurrencyMoneyCast::class, 'price' => MoneyCast::class]);

        // fill() path: the constructor assigns through the cast.
        $model->fill(['money' => new CurrencyMoney(2599, 'USD'), 'price' => new Money(7)]);

        // Before any save() the model already holds the stored form.
        self::assertSame(['amount' => 2599, 'currency' => 'USD', 'price' => 7], $model->getAttributes());
        self::assertEquals(new CurrencyMoney(2599, 'USD'), $model->getAttribute('money'));

        // A later assignment replaces the columns the earlier one wrote.
        $model->setAttribute('money', new CurrencyMoney(100, 'EUR'));
        self::assertSame('EUR', $model->getAttribute('currency'));
        self::assertSame(100, $model->getAttribute('money')->amount);

        // get() received stored values: the cast reads the columns, not the object.
        $reads = array_filter(CurrencyMoneyCast::$calls, static fn (array $c): bool => $c['method'] === 'get');
        self::assertNotEmpty($reads);
        foreach ($reads as $read) {
            self::assertNull($read['value']);
        }
    }

    #[Test]
    public function aTwoColumnCastRoundTripsThroughTheDatabase(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE wallets (id INTEGER PRIMARY KEY AUTOINCREMENT, amount INTEGER, currency TEXT)');
        Model::setConnection(new PdoConnectionAdapter($pdo));

        $wallet = new class extends Model {
            protected string $table = 'wallets';

            /** @var list<string> */
            protected array $fillable = ['money'];

            /** @var array<string, string> */
            protected array $casts = ['money' => CurrencyMoneyCast::class];
        };
        $created = $wallet::create(['money' => new CurrencyMoney(1999, 'BRL')]);

        $row = $pdo->query('SELECT amount, currency FROM wallets WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        self::assertSame(['amount' => 1999, 'currency' => 'BRL'], ['amount' => (int) $row['amount'], 'currency' => $row['currency']]);
        self::assertSame(1, $created->getKey());

        $found = $wallet::findOrFail(1);
        self::assertEquals(new CurrencyMoney(1999, 'BRL'), $found->getAttribute('money'));

        // An update through the cast writes both columns again.
        $found->setAttribute('money', new CurrencyMoney(5, 'USD'));
        $found->save();
        self::assertSame('USD', $pdo->query('SELECT currency FROM wallets WHERE id = 1')->fetchColumn());
    }

    #[Test]
    public function customCastRoundTripsThroughTheDatabaseWithBuiltinCasts(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE products (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, price INTEGER)');
        Model::setConnection(new PdoConnectionAdapter($pdo));

        $created = Product::create(['name' => 'Widget', 'price' => new Money(2599)]);
        self::assertSame(2599, (int) $pdo->query('SELECT price FROM products WHERE id = 1')->fetchColumn());

        $found = Product::findOrFail($created->getKey());
        self::assertSame(1, $found->getAttribute('id'));
        self::assertInstanceOf(Money::class, $found->getAttribute('price'));
        self::assertSame(2599, $found->getAttribute('price')->cents);
    }

    #[Test]
    public function castWithConstructorDependencyIsBuiltFromTheContainer(): void
    {
        $calls = ['count' => 0];
        Model::setCastResolver($this->container($calls));

        $model = $this->withCast(['label' => PrefixCast::class]);
        $model->setAttribute('label', 'x');

        self::assertSame('PRE:x', $model->getAttribute('label'));
    }

    #[Test]
    public function containerBuiltCastIsCachedPerClassAndBuiltOnce(): void
    {
        $calls = ['count' => 0];
        Model::setCastResolver($this->container($calls));

        $model = $this->withCast(['label' => PrefixCast::class]);
        $model->setAttribute('label', 'a');
        $model->getAttribute('label');
        $model->setAttribute('label', 'b');
        $model->getAttribute('label');

        self::assertSame(1, $calls['count'], 'the container builds the cast exactly once across reads');
    }

    #[Test]
    public function newFallbackBuildsZeroArgCastWithoutAContainer(): void
    {
        self::assertNull(Model::getConnectionResolver());

        $model = $this->withCast(['price' => MoneyCast::class]);
        $model->setAttribute('price', new Money(99));

        self::assertSame(99, $model->getAttribute('price')->cents);
    }

    /**
     * A cast-carrying model with no DB.
     *
     * @param array<string, string> $casts
     */
    private function withCast(array $casts): Model
    {
        return new class($casts) extends Model {
            protected string $table = 'casting';

            /** @var list<string> */
            protected array $guarded = [];

            /**
             * @param array<string, string> $castMap
             */
            public function __construct(array $castMap)
            {
                $this->casts = $castMap;
                parent::__construct();
            }
        };
    }

    /**
     * A container that builds PrefixCast with a fixed prefix and counts builds.
     *
     * @param array{count: int} $calls
     */
    private function container(array &$calls): ContainerInterface
    {
        return new class($calls) implements ContainerInterface {
            /**
             * @param array{count: int} $calls
             */
            public function __construct(private array &$calls) {}

            public function get(string $id): mixed
            {
                if ($id === PrefixCast::class) {
                    ++$this->calls['count'];

                    return new PrefixCast('PRE:');
                }

                throw new RuntimeException('unexpected service ' . $id);
            }

            public function has(string $id): bool
            {
                return is_a($id, CastsAttributes::class, true);
            }
        };
    }
}
