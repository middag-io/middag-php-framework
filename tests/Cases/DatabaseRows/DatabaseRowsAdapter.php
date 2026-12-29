<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\DatabaseRows;

use LogicException;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Schema\DbalSchemaBuilderAdapter;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\Framework\Exception\MiddagDuplicateRecordException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Persistence\ModelQuery;
use Middag\Framework\Persistence\Query\Expression;
use Middag\Framework\Persistence\Query\ListReader;
use Middag\Framework\Persistence\Query\Page;
use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\DatabaseRows\App\src\Document;
use Middag\Framework\Tests\Cases\DatabaseRows\App\src\Folder;
use Middag\Framework\Tests\Cases\DatabaseRows\App\src\Services;
use Middag\Framework\Tests\Cases\DatabaseServer;
use Middag\Framework\Tests\Cases\RunningApplication;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * A table declared with the attributes of the library, made by its builder,
 * written with a model, and read in pages by {@see ListReader}.
 */
final class DatabaseRowsAdapter
{
    /** The application stays alive as long as its connection is used. */
    private readonly RunningApplication $application;

    private readonly ConnectionAdapterInterface $connection;

    private readonly ListReader $lists;

    /** @var array{ModelQuery<Document>, int} the list of the last step, and its page */
    private array $last;

    /** @param array<string, mixed> $suite */
    public function __construct(array $suite, string $folder)
    {
        Services::$received = null;
        $this->application = Applications::start(
            projectDir: $folder,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            databaseUrl: DatabaseServer::emptyDatabase($folder)->url,
            rateLimit: null,
        );
        $console = $this->application->console();
        $console->setAutoExit(false);
        $output = new BufferedOutput();
        $console->run(new ArrayInput(['command' => 'services']), $output);
        $services = Services::$received ?? throw new LogicException('The service received nothing: ' . $output->fetch());
        $this->connection = $services->connection;
        $tables = (new SchemaBuilder())->loadFromClasses([Folder::class, Document::class]);
        $builder = new DbalSchemaBuilderAdapter($services->dbal);

        foreach ($tables->all() as $table) {
            $builder->createTable($table);
        }

        Model::resetSlot();
        Model::setConnection($this->connection);
        $this->lists = new ListReader($suite['page'], $suite['page_max']);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function add(array $step): array
    {
        $row = array_diff_key($step, ['op' => true, 'expect' => true]) + ['customer' => 'a'];

        try {
            Document::create($row);
        } catch (MiddagDuplicateRecordException) {
            return ['error' => 'repeated'];
        } catch (Throwable $throwable) {
            // The library has one class for every other refusal, and the kind is in the error of the driver.
            return ['error' => preg_match('/not[ -]null|cannot be null|default value/i', $throwable->getPrevious()?->getMessage() ?? '') === 1 ? 'required' : $throwable->getMessage()];
        }

        return ['id' => Document::find($step['id'])?->id];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function count(array $step): array
    {
        return ['count' => $this->ofTheCustomer()->count()];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function total(array $step): array
    {
        $rows = (new QueryBuilder('document', $this->connection))
            ->select('currency', new Expression('SUM(amount) AS total'))
            ->groupBy('currency')
            ->orderBy('currency')
            ->get();

        return ['total' => array_map(static fn (array $row): string => "{$row['currency']} {$row['total']}", $rows)];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function list(array $step): array
    {
        return $this->page($this->ofTheCustomer()->orderBy('title'), 1, $step['size'] ?? null);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function next(array $step): array
    {
        return $this->page($this->last[0], $this->last[1] + 1, $step['size'] ?? null);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function search(array $step): array
    {
        // In Postgres `like` tells a capital letter from a small one, and the rule is of the size.
        return $this->page($this->ofTheCustomer()->where(new Expression('LOWER(title)'), 'like', '%' . strtolower($step['text']) . '%')->orderBy('title'), 1, $step['size'] ?? null);
    }

    /** @return ModelQuery<Document> */
    private function ofTheCustomer(): ModelQuery
    {
        return Document::query()->where('customer', 'a');
    }

    /**
     * @param ModelQuery<Document> $query
     *
     * @return array<string, mixed>
     */
    private function page(ModelQuery $query, int $number, ?int $size): array
    {
        $this->last = [$query, $number];

        /** @var Page<Document> $page */
        $page = $this->lists->read($query, $number, $size);

        return [
            'ids' => array_map(static fn (Document $document): string => $document->id, $page->items()),
            'size' => $page->perpage(),
            'count' => $page->total(),
            'more' => $page->page() < $page->pages(),
        ];
    }
}
