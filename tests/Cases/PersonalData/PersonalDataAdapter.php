<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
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
            $ids[] = $item['id'];
        });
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
        // The library counts, and the case names: what it counts in a place has to be the rows that changed, or that stay, there.
        $answer = ['deleted' => [], 'anonymized' => [], 'detached' => [], 'kept' => [], 'expiring' => []];

        foreach ($result->places as $place => $erasure) {
            $rows = array_filter($before, static fn (array $row): bool => $row['source'] === $place && $row['person'] === $step['person']);
            $changed = [
                'deleted' => array_keys(array_diff_key($rows, Rows::$all)),
                'anonymized' => self::changedIn('text', $rows),
                'detached' => self::changedIn('detached', $rows),
            ];
            $said = ['deleted' => $erasure->erased, 'anonymized' => $erasure->anonymized, 'detached' => $erasure->detached];

            if ($said !== array_map(count(...), $changed)) {
                throw new LogicException("The library says something else of {$place}: " . json_encode([$said, $changed]));
            }

            foreach ($changed as $what => $ids) {
                array_push($answer[$what], ...$ids);
            }

            // What stays with the person in it is every row of the place, with one reason or one period.
            foreach (['kept' => $erasure->kept, 'expiring' => $erasure->expiring] as $what => $said) {
                if ($said !== [] && array_values($said) !== [count($rows)]) {
                    throw new LogicException("The library says something else of {$place}: " . json_encode($said));
                }

                if ($said !== []) {
                    array_push($answer[$what], ...array_map(static fn (string $id): array => [$id, array_key_first($said)], array_keys($rows)));
                }
            }
        }

        foreach (array_keys($answer) as $what) {
            sort($answer[$what]);
        }

        return ['status' => $result->isComplete() ? 'done' : 'incomplete', 'failed' => $result->failed] + $answer;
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

    /**
     * @param array<string, array<string, mixed>> $rows
     *
     * @return list<string> the ids of the rows that are still there, with another value in the field
     */
    private static function changedIn(string $field, array $rows): array
    {
        return array_keys(array_filter($rows, static fn (array $row, string $id): bool => isset(Rows::$all[$id]) && Rows::$all[$id][$field] !== $row[$field], ARRAY_FILTER_USE_BOTH));
    }
}
