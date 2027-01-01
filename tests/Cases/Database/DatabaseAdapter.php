<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Column;
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\Framework\Database\OutsideInTransactionException;
use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;
use Middag\Framework\Database\Schema\MysqlVersionTracker;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\Framework\Exception\MiddagDuplicateRecordException;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Database\App\src\Services;
use Middag\Framework\Tests\Cases\DatabaseServer;
use Middag\Framework\Tests\Cases\RunningApplication;
use PDO;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Runs the steps of a case on the connection of the library.
 *
 * Two ways in: the connection that a service of a standalone application
 * receives, and a {@see PdoConnectionAdapter} that the application builds.
 */
final class DatabaseAdapter
{
    public const string APPLICATION = 'application';

    public const string CONNECTION = 'connection';

    private ConnectionAdapterInterface $connection;

    private Connection $dbal;

    private PDO $pdo;

    private ?TransactionManagerInterface $transactions = null;

    private ?MailerInterface $mailer = null;

    /** The application stays alive as long as its connection is used. */
    private ?RunningApplication $application = null;

    private readonly MysqlVersionTracker $version;

    /** @var list<string> the calls to other systems that happened in this write */
    private array $called = [];

    /**
     * @param array<string, mixed> $suite
     * @param array<string, mixed> $case
     */
    public function __construct(private readonly array $suite, array $case, string $path, string $folder)
    {
        $server = DatabaseServer::emptyDatabase($folder);

        if ($path === self::APPLICATION) {
            $this->fromTheApplication($folder, $server);
        } else {
            $this->pdo = new PDO(...$server->pdo);
            $this->connection = new PdoConnectionAdapter($this->pdo);
            $this->dbal = DriverManager::getConnection($server->dbal);
        }

        $this->version = new MysqlVersionTracker($this->connection, 'cases');

        if (!($case['empty'] ?? false)) {
            $this->migrate(['files' => ['0001_base']]);
        }
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function write(array $step): array
    {
        $this->called = [];

        try {
            $this->connection->transaction(function (ConnectionAdapterInterface $connection) use ($step): void {
                // What goes outside waits for the commit, by the operation of the library.
                foreach ($step['then'] ?? [] as $name) {
                    $this->transactions?->afterCommit(fn () => $this->callOutside($name));
                }

                $this->steps($connection, $step['steps']);
            });
        } catch (Throwable $throwable) {
            return ['result' => 'undone'] + $this->called() + self::code($throwable);
        }

        return ['result' => 'done'] + $this->called();
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function get(array $step): array
    {
        return $this->connection->find($step['table'], ['id' => $step['id']]) ?? ['missing' => true];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function migrate(array $step): array
    {
        $migrations = [];

        foreach ($step['files'] as $file) {
            $migrations[(int) $file] = $this->suite['migrations'][$file]['steps'];
        }

        // The order of the code is of the application. The library says from which version, and if anything runs.
        ksort($migrations);

        $builder = new SchemaBuilder();

        foreach (self::columnsAfter($migrations) as $table => $columns) {
            $builder->register(['name' => $table, 'keys' => [['type' => 'primary', 'fields' => ['id']]], 'columns' => [
                ['name' => 'id', 'type' => 'varchar', 'length' => 64, 'notnull' => true],
                ...array_map(static fn (string $column): array => ['name' => $column, 'type' => 'varchar', 'length' => 255], $columns),
            ]]);
        }

        $runner = new CaseMigrations($builder, new DbalSchemaBuilderAdapter($this->dbal), $this->version, $this->connection, $migrations, $step['dies_after'] ?? null);
        $before = $this->inPlace($step['files']);
        $error = null;

        try {
            $runner->upgradeTo(max(array_keys($migrations)));
        } catch (Refusal $refusal) {
            $error = $refusal->getMessage();
        }

        $applied = array_values(array_diff($this->inPlace($step['files']), $before));
        sort($applied);

        // With everything in place, the library does not call the code of the application again.
        return ['error' => $error, 'applied' => $applied === [] && $error === null && $runner->ran ? ['nothing new, and it ran'] : $applied];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function version(array $step): array
    {
        foreach (array_keys($this->suite['migrations']) as $file) {
            if ((int) $file === $this->version->getVersion()) {
                return ['version' => $file];
            }
        }

        return ['version' => null];
    }

    private function fromTheApplication(string $folder, DatabaseServer $server): void
    {
        $this->application = Applications::start(
            projectDir: $folder,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            databaseUrl: $server->url,
            rateLimit: null,
        );
        $console = $this->application->console();
        $console->setAutoExit(false);
        $output = new BufferedOutput();
        $services = $console->run(new ArrayInput(['command' => 'services']), $output) === 0 ? Services::$received : null;
        $services ?? throw new LogicException('The service received nothing: ' . $output->fetch());
        $this->connection = $services->connection;
        $this->transactions = $services->transactions;
        $this->dbal = $services->dbal;
        $this->mailer = $services->mailer;
        $this->pdo = $services->dbal->getNativeConnection();
    }

    /**
     * The migrations that the database has, and that the library recorded. The
     * structure is read by DBAL, and not by the library.
     *
     * @param list<string> $files
     *
     * @return list<string>
     */
    private function inPlace(array $files): array
    {
        $schema = $this->dbal->createSchemaManager();

        return array_values(array_filter($files, function (string $file) use ($schema): bool {
            foreach (self::columnsAfter([$this->suite['migrations'][$file]['steps']]) as $table => $columns) {
                if (!$schema->tablesExist([$table]) || array_diff($columns, array_map(static fn (Column $column): string => $column->getName(), $schema->listTableColumns($table))) !== []) {
                    return false;
                }
            }

            return $this->version->getVersion() >= (int) $file;
        }));
    }

    /**
     * @param array<int, list<array<string, mixed>>> $migrations
     *
     * @return array<string, list<string>> the columns that they bring, by table
     */
    private static function columnsAfter(array $migrations): array
    {
        $tables = [];

        foreach (array_merge(...$migrations) as $step) {
            $tables[$step['table']] = [...$tables[$step['table']] ?? [], ...match ($step['do']) {
                'add_table' => $step['columns'],
                'add_column' => [$step['column']],
                default => [],
            }];
        }

        return $tables;
    }

    /** @param list<array<string, mixed>> $steps */
    private function steps(ConnectionAdapterInterface $connection, array $steps): void
    {
        foreach ($steps as $step) {
            match ($step['do']) {
                'inner' => $this->inner($connection, $step),
                'insert' => $this->insert($connection, $step),
                'change' => $this->change($connection, $step),
                'remove' => $this->remove($connection, $step),
                'remove_all' => (new QueryBuilder($step['table'], $connection))->deleteAll(),
                'fail' => throw new Refusal($step['code']),
                'outside' => $this->callOutside($step['name']),
                // By the side of the library, as when the server does it.
                'ended_by_database' => $this->pdo->exec('ROLLBACK'),
            };
        }
    }

    /** @param array<string, mixed> $step */
    private function inner(ConnectionAdapterInterface $connection, array $step): void
    {
        try {
            $connection->transaction(fn (ConnectionAdapterInterface $inner) => $this->steps($inner, $step['steps']));
        } catch (Throwable $throwable) {
            if (!($step['caught'] ?? false)) {
                throw $throwable;
            }
        }
    }

    /** @param array<string, mixed> $step */
    private function insert(ConnectionAdapterInterface $connection, array $step): void
    {
        $row = ['id' => $step['id']] + $step['set'];

        if ($step['if_absent'] ?? false) {
            (new QueryBuilder($step['table'], $connection))->upsert([$row], 'id', []);
        } else {
            $connection->insert($step['table'], $row);
        }
    }

    /** @param array<string, mixed> $step */
    private function change(ConnectionAdapterInterface $connection, array $step): void
    {
        $query = (new QueryBuilder($step['table'], $connection))->where('id', $step['id']);

        foreach ($step['where'] ?? [] as $column => $value) {
            $query->where($column, $value);
        }

        $changed = $query->update($step['set']);

        // The library says how many. To compare is of the product, and so is the code.
        if (isset($step['rows']) && $changed !== $step['rows']) {
            throw new Refusal($step['code'] ?? 'no code');
        }
    }

    /**
     * The two operations of the library that remove. One that accepts is enough to fail.
     *
     * @param array<string, mixed> $step
     */
    private function remove(ConnectionAdapterInterface $connection, array $step): void
    {
        $query = new QueryBuilder($step['table'], $connection);

        foreach ($step['where'] as $column => $value) {
            $query->where($column, $value);
        }

        try {
            $query->delete();
        } catch (LogicException) {
            $connection->delete($step['table'], $step['where']);
        }
    }

    private function callOutside(string $name): void
    {
        $this->mailer?->send((new Email())->from('from@school.example')->to('to@school.example')->text($name));
        $this->called[] = $this->pdo->inTransaction() ? "{$name}, before the commit" : $name;
    }

    /** @return array{called?: list<string>} nothing on the path with no work for after the commit: there, who writes calls */
    private function called(): array
    {
        return $this->transactions instanceof TransactionManagerInterface ? ['called' => $this->called] : [];
    }

    /**
     * The library says the kind of error with a class, and these are the codes of the cases.
     *
     * @return array{code: string, text?: null|string}
     */
    private static function code(Throwable $throwable): array
    {
        $message = $throwable->getMessage();
        $driver = $throwable->getPrevious()?->getMessage() ?? '';
        $text = $driver !== '' && str_contains($message, $driver) ? $message : null;

        return match (true) {
            $throwable instanceof Refusal => ['code' => $message],
            $throwable instanceof OutsideInTransactionException => ['code' => $throwable->getErrorCode()],
            $throwable instanceof InvalidArgumentException => ['code' => 'name_invalid'],
            $throwable instanceof MiddagDuplicateRecordException => ['code' => 'repeated', 'text' => $text],
            !$throwable instanceof MiddagPersistenceException => ['code' => $throwable::class, 'text' => $message],
            str_contains($message, 'refusing to delete all rows') => ['code' => 'condition_required'],
            str_contains($message, 'The database ended the transaction') => ['code' => 'transaction_ended'],
            default => ['code' => 'database_error', 'text' => $text],
        };
    }
}
