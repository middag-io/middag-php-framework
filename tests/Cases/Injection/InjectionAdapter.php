<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Injection;

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\RunningApplication;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Throwable;

/**
 * Writes the parts as the classes of a standalone application, starts it, and
 * reads the errors that it tells.
 */
final class InjectionAdapter
{
    /** @var class-string<AbstractFacade> the base of the facades: a plugin has one of its own */
    public static string $facadeBase = AbstractFacade::class;

    /** @var list<TemporaryProject> */
    private array $projects = [];

    private Parts $parts;

    private ?RunningApplication $application = null;

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function build(array $step): array
    {
        $this->projects[] = $project = TemporaryProject::from(__DIR__ . '/App');
        $this->parts = new Parts($project->directory);
        $this->parts->write($step['parts'], $step['choose'] ?? []);
        $names = array_column($step['parts'], 'name');

        foreach ($step['replace'] ?? [] as $name => $by) {
            $this->parts->writeReplacement($name, $by, in_array($name, $names, true));
        }

        try {
            $this->application = Applications::start(
                projectDir: $project->directory,
                debug: false,
                authenticator: NoAuthenticator::None,
                accessDefault: AccessDefault::Public,
                environment: 'test',
                trustedHosts: ['^localhost$'],
            );
        } catch (Throwable $throwable) {
            return ['errors' => $this->errors($throwable)];
        }

        foreach ($step['replace'] ?? [] as $name => $by) {
            $class = $this->parts->classOf($by);

            $facade = $this->parts->classOf($name) . 'Facade';
            // Somebody already asked for the part, and sees the new one too.
            $facade::getFacadeRoot();
            $facade::swap(new $class());
        }

        return ['errors' => []];
    }

    /**
     * Fetches a part from outside, by its name.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function get(array $step): array
    {
        try {
            return ['made' => $this->application?->container()->get($this->parts->classOf($step['name']))->made];
        } catch (ServiceNotFoundException $exception) {
            // The container says which of the two it is.
            return ['error' => str_contains($exception->getMessage(), 'non-existent') ? 'unknown' : (str_contains($exception->getMessage(), 'removed or inlined') ? 'closed' : $exception->getMessage())];
        }
    }

    public function remove(): void
    {
        foreach ($this->projects as $project) {
            $project->remove();
        }
    }

    /**
     * What the start told, in the words of the cases. What is not known stays as it is.
     *
     * @return list<string>
     */
    private function errors(Throwable $throwable): array
    {
        $lines = preg_split('/\n- /', $throwable->getMessage()) ?: [];

        if (count($lines) > 1) {
            array_shift($lines);
        }

        return array_map(function (string $line): string {
            if (preg_match('/service "(?<who>[^"]+)": argument "\$\w+" of method "[^"]+" references (?:interface|class) "(?<what>[^"]+)" but no such service exists\.(?:.* existing services: (?<some>.+)\.)?/', $line, $match) === 1) {
                preg_match_all('/"([^"]+)"/', $match['some'] ?? '', $some);

                return $this->parts->nameOf($match['who']) . ' needs ' . $this->parts->nameOf($match['what'])
                    . ($some[1] === [] ? '' : ': ' . implode(' or ', array_map($this->parts->nameOf(...), $some[1])));
            }

            if (preg_match('/^Circular reference detected .* path: "(?<path>[^"]+)"/', $line, $match) === 1) {
                return 'circle ' . implode(' > ', array_map($this->parts->nameOf(...), explode(' -> ', $match['path'])));
            }

            if (preg_match('/^The facade accessor "(?<name>[^"]+)" names no service/', $line, $match) === 1) {
                return 'nothing to replace: ' . $this->parts->nameOf($match['name']);
            }

            return $line;
        }, $lines);
    }
}
