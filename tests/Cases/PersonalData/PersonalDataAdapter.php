<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\PersonalData;

use ArgumentCountError;
use Composer\Autoload\ClassLoader;
use Fiber;
use LogicException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Privacy\ErasureResult;
use Middag\Framework\Privacy\PersonalData;
use Middag\Framework\Privacy\PlaceErasure;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\PersonalData\App\src\Rows;
use Middag\Framework\Tests\Cases\PersonalData\App\src\Services;
use Middag\Framework\Tests\Cases\RunningApplication;
use ReflectionClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Exports and erases with the service that a standalone application receives,
 * over seven places that the application declares. A place says numbers, and
 * the ids of a step are the rows that changed.
 */
final readonly class PersonalDataAdapter
{
    /** The application stays alive as long as its service is used. */
    private RunningApplication $application;

    private PersonalData $data;

    /** @param array<string, mixed> $suite */
    public function __construct(array $suite, string $folder)
    {
        Rows::$all = [];

        foreach ($suite['data'] as [$source, , $id, $person, $text]) {
            Rows::$all[$id] = ['source' => $source, 'person' => $person, 'text' => $text, 'detached' => false];
        }

        Services::$received = null;
        $this->application = Applications::start(
            projectDir: $folder,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            rateLimit: null,
        );
        $console = $this->application->console();
        $console->setAutoExit(false);
        $output = new BufferedOutput();
        $console->run(new ArrayInput(['command' => 'services']), $output);
        $this->data = Services::$received->data ?? throw new LogicException('The service received nothing: ' . $output->fetch());
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function export(array $step): array
    {
        Rows::$fails = $step['fails'] ?? null;
        $ids = [];
        $result = $this->data->export($step['person'], static function (string $place, array $item) use (&$ids): void {
            $ids[] = [$place, $item['id']];
        });
        // What a place gave before it failed is not a whole answer of it.
        $ids = array_column(array_filter($ids, static fn (array $one): bool => !in_array($one[0], $result->failed, true)), 1);
        sort($ids);

        return ['status' => $result->isComplete() ? 'done' : 'incomplete', 'failed' => $result->failed, 'ids' => $ids];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function erase(array $step): array
    {
        [Rows::$fails, Rows::$diesAfter, Rows::$erased] = [$step['fails'] ?? null, $step['dies_after'] ?? null, 0];
        $before = Rows::$all;
        $process = new Fiber(fn (): ErasureResult => $this->data->erase($step['person']));
        $process->start();

        if ($process->isSuspended()) {
            return ['status' => 'died'];
        }

        /** @var ErasureResult $result */
        $result = $process->getReturn();
        $end = ['deleted' => [], 'anonymized' => [], 'kept' => []];

        foreach ($result->places as $place => $erasure) {
            $rows = array_keys(array_filter($before, static fn (array $row): bool => $row['source'] === $place && $row['person'] === $step['person']));
            $changed = array_values(array_filter($rows, static fn (string $id): bool => ($before[$id] ?? null) !== (Rows::$all[$id] ?? null)));

            if ($erasure->erased > 0) {
                array_push($end['deleted'], ...$changed);
            }

            if ($erasure->anonymized > 0) {
                array_push($end['anonymized'], ...$changed);
            }

            foreach (array_keys($erasure->kept) as $reason) {
                array_push($end['kept'], ...array_map(static fn (string $id): array => [$id, $reason], $rows));
            }
        }

        sort($end['deleted']);
        sort($end['anonymized']);
        // The library says a row that points to nobody as one that is anonymous.
        $detached = $end['anonymized'] === [] ? ['detached' => []] : [];

        return ['status' => $result->isComplete() ? 'done' : 'incomplete', 'failed' => $result->failed] + $end + $detached;
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function get(array $step): array
    {
        return Rows::$all[$step['id']] ?? ['missing' => true];
    }

    /**
     * A screen takes the name from the registration.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function shown(array $step): array
    {
        $names = [];
        $former = [];

        foreach ($step['ids'] as $id) {
            $person = (string) Rows::$all[$id]['person'];
            $name = array_values(Rows::of('student', $person))[0]['text'] ?? null;
            $name === null ? $former[$person] = true : $names[$name] = true;
        }

        return ['names' => array_keys($names), 'former' => count($former)];
    }

    /**
     * Nothing in the library knows the tables of the application.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function start(array $step): array
    {
        return ['ready' => true, 'error' => null];
    }

    /**
     * What the case does not say is not said to the library either.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function declare(array $step): array
    {
        if (isset($step['on_erase'])) {
            try {
                PlaceErasure::nothing()->withKept();
            } catch (ArgumentCountError) {
                return ['error' => 'reason_required'];
            }

            return ['error' => null];
        }

        // A class that does not say it cannot exist, and PHP ends the process that loads it.
        $code = 'require $argv[1]; final class Contract implements Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface { public static function name(): string { return "contract"; } public function export(int|string $person): iterable { return []; } }';
        exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, '-d', 'display_errors=1', '-r', $code, dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/autoload.php'])) . ' 2>&1', $output);

        return ['error' => str_contains(implode('', $output), 'PersonalDataPlaceInterface::erase') ? 'on_erase_required' : null];
    }
}
