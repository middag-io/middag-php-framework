<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Customer;

use LogicException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Customer\App\src\Contract;
use Middag\Framework\Tests\Cases\Customer\App\src\CustomerScope;
use Middag\Framework\Tests\Cases\Customer\App\src\Payment;
use Middag\Framework\Tests\Cases\Customer\App\src\Services;
use Middag\Framework\Tests\Cases\DatabaseServer;
use Middag\Framework\Tests\Cases\RunningApplication;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * Reads and writes with the models of a standalone application. Each class has
 * the filter of the customer on it, with `#[ScopedBy]`.
 */
final readonly class CustomerAdapter
{
    /** The application stays alive as long as its connection is used. */
    private RunningApplication $application;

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
        $connection = Services::$received->connection ?? throw new LogicException('The service received nothing: ' . $output->fetch());
        $connection->execute('CREATE TABLE contract (id VARCHAR(20) PRIMARY KEY, customer VARCHAR(20) NOT NULL, title VARCHAR(100) NOT NULL)');
        $connection->execute('CREATE TABLE payment (id VARCHAR(20) PRIMARY KEY, customer VARCHAR(20) NOT NULL, contract VARCHAR(20) NOT NULL)');
        Model::resetSlot();
        Model::setConnection($connection);

        foreach ($suite['data']['contract'] as [$customer, $id, $title]) {
            $connection->insert('contract', ['id' => $id, 'customer' => $customer, 'title' => $title]);
        }

        foreach ($suite['data']['payment'] as [$customer, $id, $contract]) {
            $connection->insert('payment', ['id' => $id, 'customer' => $customer, 'contract' => $contract]);
        }

        // A payment of another customer that names a contract of `a`: the key of the relation alone would bring it.
        $connection->insert('payment', ['id' => 'pb2', 'customer' => 'b', 'contract' => 'a1']);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function request(array $step): array
    {
        CustomerScope::$customer = $step['customer'];

        return match ($step['do']) {
            'list' => ['ids' => Contract::query()->orderBy('id')->pluck('id')],
            'count' => ['count' => Contract::query()->count()],
            'get' => $this->found($step['id'], static fn (Contract $contract): array => ['title' => $contract->title]),
            'change' => $this->byId($step['id'], static function (Contract $contract) use ($step): void {
                $contract->fill($step['set'])->save();
            }, $step['set']),
            'remove' => $this->byId($step['id'], static function (Contract $contract): void {
                $contract->delete();
            }),
            'related' => $this->found($step['id'], static fn (Contract $contract): array => ['ids' => $contract->payments()->getResults()->map(static fn (Payment $payment): string => $payment->id)->all()]),
            'search' => ['ids' => $this->search($step['any'])],
            default => throw new LogicException("No operation for {$step['do']}."),
        };
    }

    /** @param callable(Contract): array<string, mixed> $answer @return array<string, mixed> */
    private function found(string $id, callable $answer): array
    {
        $contract = Contract::find($id);

        return $contract instanceof Contract ? $answer($contract) : ['error' => 'not_found'];
    }

    /**
     * The three ways to write by id: read first, by a condition, and with a model
     * that somebody read before, for another customer. One that writes is enough
     * to fail.
     *
     * @param callable(Contract): void  $write
     * @param null|array<string, mixed> $set
     *
     * @return array<string, mixed>
     */
    private function byId(string $id, callable $write, ?array $set = null): array
    {
        $byCondition = Contract::query()->where('id', $id);
        $written = $set === null ? $byCondition->delete() : $byCondition->update($set);
        $contract = Contract::find($id);

        if ($contract instanceof Contract) {
            $write($contract);
            ++$written;
        }

        $customer = CustomerScope::$customer;
        CustomerScope::$customer = 'b';
        $kept = Contract::find($id);
        CustomerScope::$customer = $customer;

        if ($kept instanceof Contract) {
            try {
                $write($kept);
            } catch (Throwable) {
                // Refused with an error, or with no row written: the next step reads the row.
            }
        }

        return $written === 0 ? ['error' => 'not_found'] : ['written' => $written];
    }

    /**
     * Each text goes last once, because what is beside the filter is what the
     * filter would hold if the alternatives were not one condition.
     *
     * @param list<string> $titles
     *
     * @return list<string>
     */
    private function search(array $titles): array
    {
        $found = [];

        foreach ($titles as $last) {
            $query = Contract::query();

            foreach ([...array_diff($titles, [$last]), $last] as $title) {
                $query->orWhere('title', $title);
            }

            array_push($found, ...$query->pluck('id'));
        }

        $found = array_values(array_unique($found));
        sort($found);

        return $found;
    }
}
