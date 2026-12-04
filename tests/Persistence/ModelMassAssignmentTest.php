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

use InvalidArgumentException;
use LogicException;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Http\Inertia\InertiaResponse;
use Middag\Framework\Persistence\Model;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Mass assignment is closed by default; $hidden keeps attributes out of
 * serialization.
 *
 * @internal
 */
#[CoversClass(Model::class)]
final class ModelMassAssignmentTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, role TEXT, password TEXT)');
        Model::setConnection(new PdoConnectionAdapter($this->pdo));
    }

    protected function tearDown(): void
    {
        Model::setConnectionResolver(null);
    }

    #[Test]
    public function aModelThatDeclaresNeitherListRefusesMassAssignment(): void
    {
        $model = new class extends Model {
            protected string $table = 'accounts';
        };

        self::assertTrue($model->isGuarded('name'));
        self::assertFalse($model->isFillable('name'));

        // Direct assignment is not mass assignment.
        $model->setAttribute('name', 'Ada');
        $model->role = 'admin';
        self::assertSame(['name' => 'Ada', 'role' => 'admin'], $model->getAttributes());

        // An empty array is not an attempt to assign anything.
        $model->fill([]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Add [name] to the $fillable property');
        $model->fill(['name' => 'Ada']);
    }

    #[Test]
    public function constructingAClosedModelWithAttributesThrows(): void
    {
        $this->expectException(LogicException::class);

        new class(['name' => 'Ada']) extends Model {
            protected string $table = 'accounts';
        };
    }

    #[Test]
    public function firstOrNewOnAClosedModelThrowsInsteadOfDroppingKeys(): void
    {
        $class = new class extends Model {
            protected string $table = 'accounts';
        };

        $this->expectException(LogicException::class);
        $class::firstOrNew(['name' => 'Ada'], ['role' => 'admin']);
    }

    #[Test]
    public function fillableWinsOverTheDefaultGuard(): void
    {
        $model = new class(['name' => 'Ada', 'role' => 'admin']) extends Model {
            protected string $table = 'accounts';

            /** @var list<string> */
            protected array $fillable = ['name'];
        };

        self::assertSame(['name' => 'Ada'], $model->getAttributes());
    }

    #[Test]
    public function fillableWinsOverAGuardedListThatNamesTheSameKey(): void
    {
        $model = new class(['name' => 'Ada', 'role' => 'admin']) extends Model {
            protected string $table = 'accounts';

            /** @var list<string> */
            protected array $fillable = ['name', 'role'];

            /** @var list<string> */
            protected array $guarded = ['role'];
        };

        self::assertSame(['name' => 'Ada', 'role' => 'admin'], $model->getAttributes());
    }

    #[Test]
    public function aGuardedListBlocksItsKeysCaseInsensitively(): void
    {
        $model = new class(['name' => 'Ada', 'Role' => 'admin', 'password' => 'x']) extends Model {
            protected string $table = 'accounts';

            /** @var list<string> */
            protected array $guarded = ['role', 'password'];
        };

        self::assertSame(['name' => 'Ada'], $model->getAttributes());
    }

    #[Test]
    public function anOpenModelSkipsDottedAndUnderscoredKeys(): void
    {
        $model = new class(['name' => 'Ada', 'accounts.role' => 'admin', '_token' => 'abc']) extends Model {
            protected string $table = 'accounts';

            /** @var list<string> */
            protected array $guarded = [];
        };

        self::assertSame(['name' => 'Ada'], $model->getAttributes());
    }

    #[Test]
    public function anOpenModelCannotWriteAKeyThatIsNotAColumnNameIntoTheInsert(): void
    {
        $class = new class extends Model {
            protected string $table = 'accounts';

            /** @var list<string> */
            protected array $guarded = [];
        };

        try {
            $class::create(['name' => 'Ada', 'role) VALUES (1); DROP TABLE accounts; --' => 'x']);
            self::fail('The key reached the insert.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertStringContainsString('Invalid SQL column name', $invalidArgumentException->getMessage());
        }

        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM accounts')->fetchColumn());
    }

    #[Test]
    public function hiddenAttributesAreLeftOutOfSerializationButStayReadableAndPersisted(): void
    {
        $class = new class extends Model {
            protected string $table = 'accounts';

            /** @var list<string> */
            protected array $fillable = ['name', 'password'];

            /** @var list<string> */
            protected array $hidden = ['password'];
        };

        $model = $class::create(['name' => 'Ada', 'password' => 'secret']);

        self::assertSame(['password'], $model->getHidden());
        self::assertSame('secret', $model->getAttribute('password'));
        self::assertSame(['name' => 'Ada', 'id' => 1], $model->toArray());
        self::assertSame(['name' => 'Ada', 'id' => 1], $model->jsonSerialize());
        self::assertSame('{"name":"Ada","id":1}', json_encode($model));
        self::assertSame('secret', $this->pdo->query('SELECT password FROM accounts WHERE id = 1')->fetchColumn());

        $loaded = $class::find(1);
        self::assertInstanceOf(Model::class, $loaded);
        self::assertArrayNotHasKey('password', $loaded->toArray());
    }

    #[Test]
    public function hiddenAttributesStayOutOfInertiaProps(): void
    {
        $model = new class extends Model {
            protected string $table = 'accounts';

            /** @var list<string> */
            protected array $hidden = ['password'];
        };
        $model->setAttribute('name', 'Ada');
        $model->setAttribute('password', 'secret');

        $request = Request::create('/accounts/1', 'GET', server: ['HTTP_X_INERTIA' => 'true']);
        $response = (new InertiaResponse('Account', ['account' => $model], $request))->toResponse();

        $decoded = json_decode((string) $response->getContent(), true);
        self::assertIsArray($decoded);
        self::assertSame(['name' => 'Ada'], $decoded['props']['account']);
        self::assertStringNotContainsString('secret', (string) $response->getContent());
    }

    #[Test]
    public function hiddenAttributesStayOutOfAPaginatedInertiaProp(): void
    {
        $this->pdo->exec("INSERT INTO accounts (name, role, password) VALUES ('Ada', 'admin', 'secret')");
        $model = new class extends Model {
            protected string $table = 'accounts';

            /** @var list<string> */
            protected array $hidden = ['password'];
        };

        $page = $model::query()->paginate(1, 20);

        $request = Request::create('/accounts', 'GET', server: ['HTTP_X_INERTIA' => 'true']);
        $response = (new InertiaResponse('Accounts', ['accounts' => $page], $request))->toResponse();

        $decoded = json_decode((string) $response->getContent(), true);
        self::assertIsArray($decoded);
        self::assertSame([['id' => 1, 'name' => 'Ada', 'role' => 'admin']], $decoded['props']['accounts']);
        self::assertStringNotContainsString('secret', (string) $response->getContent());
        self::assertStringNotContainsString('password', (string) $response->getContent());
    }

    #[Test]
    public function hiddenAttributesStayOutOfAModelWrappedInADtoProp(): void
    {
        $model = new class extends Model {
            protected string $table = 'accounts';

            /** @var list<string> */
            protected array $hidden = ['password'];
        };
        $model->setAttribute('name', 'Ada');
        $model->setAttribute('password', 'secret');

        $dto = new ModelMassAssignmentDto($model, 'owner');

        $request = Request::create('/accounts/1', 'GET', server: ['HTTP_X_INERTIA' => 'true']);
        $response = (new InertiaResponse('Account', ['membership' => $dto], $request))->toResponse();

        $decoded = json_decode((string) $response->getContent(), true);
        self::assertIsArray($decoded);
        self::assertSame(['account' => ['name' => 'Ada'], 'label' => 'owner'], $decoded['props']['membership']);
        self::assertStringNotContainsString('secret', (string) $response->getContent());
    }

    #[Test]
    public function aVisibleAllowlistKeepsOnlyItsKeysInToArrayAndJson(): void
    {
        $class = new class extends Model {
            protected string $table = 'accounts';

            /** @var list<string> */
            protected array $fillable = ['name', 'role', 'password'];

            /** @var list<string> */
            protected array $visible = ['id', 'name', 'password'];

            /** @var list<string> */
            protected array $hidden = ['password'];
        };

        $model = $class::create(['name' => 'Ada', 'role' => 'admin', 'password' => 'secret']);

        // $visible lists password but $hidden still removes it; role is not on the allowlist.
        self::assertSame(['name' => 'Ada', 'id' => 1], $model->toArray());
        self::assertSame('{"name":"Ada","id":1}', json_encode($model));
        self::assertSame('admin', $model->getAttribute('role'));
        self::assertSame(['id', 'name', 'password'], $model->getVisible());
    }

    #[Test]
    public function aMassAssignedKeyOutsideFillableNeverReachesTheRow(): void
    {
        $class = new class extends Model {
            protected string $table = 'accounts';

            /** @var list<string> */
            protected array $fillable = ['name'];
        };

        // 'role' is not fillable and $fillable is declared, so it is skipped silently (Laravel).
        $model = $class::create(['name' => 'Ada', 'role' => 'admin']);

        self::assertSame('Ada', $this->pdo->query('SELECT name FROM accounts WHERE id = 1')->fetchColumn());
        self::assertNull($this->pdo->query('SELECT role FROM accounts WHERE id = 1')->fetchColumn());
        self::assertNull($model->getAttribute('role'));
    }
}

/**
 * A DTO that carries a Model as a public property.
 *
 * @internal
 */
final readonly class ModelMassAssignmentDto
{
    public function __construct(
        public Model $account,
        public string $label,
    ) {}
}
