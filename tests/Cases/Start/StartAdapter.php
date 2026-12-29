<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Start;

use FilesystemIterator;
use LogicException;
use Middag\Framework\Exception\MiddagLifecycleViolationException;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\ContainerFactory;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Tests\Cases\Access\WebServer;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Injection\Parts;
use Middag\Framework\Tests\Cases\RunningApplication;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Psr\Log\AbstractLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use stdClass;
use Stringable;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Writes the parts of a case as the classes of a standalone application, starts
 * it with the options that the case says, and reads the errors.
 *
 * What the case does not say is not given: the option is left out of the call.
 * Every part is an entry of the application, so none is taken out as not used.
 */
final class StartAdapter extends AbstractLogger
{
    /** @var array<string, array{project: TemporaryProject, parts: Parts, application: null|RunningApplication}> */
    private array $applications = [];

    /** @var array<string, RunningApplication> the ones that answer more than one request in this process */
    private array $running = [];

    /** @var array<string, array<string, mixed>> the start of each application */
    private array $steps = [];

    /** @var list<TemporaryProject> */
    private array $projects = [];

    /** @var list<array{string, array<string, mixed>}> */
    private array $lines = [];

    /** @param array<string, mixed> $context */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->lines[] = [(string) $message, $context];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function start(array $step): array
    {
        $this->lines = [];
        $this->projects[] = $project = TemporaryProject::from(__DIR__ . '/App');
        $parts = new Parts($project->directory);
        $this->write($step, $project, $parts);
        $name = $step['app'] ?? '';
        $this->steps[$name] = $step;
        $this->applications[$name] = ['project' => $project, 'parts' => $parts, 'application' => null];

        if (isset($step['prepared'])) {
            // What another start left on the disk of this same application.
            $this->application(['version' => $step['prepared']] + $step, $project);
        }

        $before = count($this->filesOf($project));

        try {
            $application = $this->application($step, $project);
        } catch (Throwable $throwable) {
            return ['started' => false, 'errors' => $this->errors($throwable, $parts)];
        }

        $rebuilt = count($this->filesOf($project)) > $before;
        $leftOut = $this->leftOut($step, $application, $parts);
        $this->applications[$name]['application'] = $application;

        return [
            'started' => true,
            'errors' => [],
            'rebuilt' => $rebuilt,
            'left_out' => $leftOut,
        ] + $this->seen($step, $project);
    }

    /**
     * {@see RunningApplication} has nothing to add a part with, and gives a container
     * that is only read. The class that it is built with has one, so that is
     * where somebody tries.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function bind(array $step): array
    {
        $factory = new ContainerFactory();
        $factory->build(new class implements BootstrapInterface {
            public function platform(): string
            {
                return 'standalone';
            }

            public function getProjectRoot(): string
            {
                return __DIR__;
            }

            public function getOptions(): array
            {
                return [];
            }

            public function configure(ContainerBuilder $builder): void {}
        });

        try {
            $factory->addSynthetic($step['name'], new stdClass());

            return ['error' => null];
        } catch (MiddagLifecycleViolationException) {
            return ['error' => 'already_started'];
        } finally {
            $factory->reset();
        }
    }

    /**
     * Two requests in one process, which out of a web server the library has
     * only in the test environment.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function request(array $step): array
    {
        $name = $step['app'] ?? '';
        $application = $this->running[$name] ??= $this->application(['environment' => 'test'] + $this->steps[$name], $this->applications[$name]['project']);
        $response = $this->ask($application, '/', $step['person'] ?? null);

        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function prepared(array $step): array
    {
        $files = $this->filesOf($this->applications['']['project']);
        $found = array_filter($files, static fn (string $file): bool => str_contains((string) file_get_contents($file), $step['look_for']));

        return ['has_secret' => $files === [] ? null : $found !== []];
    }

    public function remove(): void
    {
        foreach ($this->projects as $project) {
            $project->remove();
        }
    }

    /**
     * The options of the call, as the case says them. What it does not say is not here.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public static function options(array $step, string $folder): array
    {
        $key = $step['settings']['api_key'] ?? '';

        return [
            'projectDir' => $folder,
            'authenticator' => SessionAuthenticator::class,
            'trustedHosts' => ['^127\.0\.0\.1$', '^localhost$'],
            // A setting that is wrong: the address of the mail server, with nothing in it.
            'mailerDsn' => ($step['settings_ok'] ?? true) ? "smtp://user:{$key}@localhost" : '',
        ] + (isset($step['environment']) ? ['environment' => $step['environment']] : [])
          + (isset($step['debug']) ? ['debug' => $step['debug']] : [])
          + (isset($step['access']) ? ['accessDefault' => $step['access'] === 'closed' ? AccessDefault::RequireLogin : AccessDefault::Public] : [])
          + (isset($step['version']) ? ['version' => $step['version']] : []);
    }

    /**
     * What a visitor sees, in a web server: the session of an application with no
     * host does not open out of one.
     *
     * @param array<string, mixed> $step
     *
     * @return array{details: bool, access: string}
     */
    private function seen(array $step, TemporaryProject $project): array
    {
        $server = new WebServer(Applications::process('start', __DIR__ . '/server.php'), $project->directory, ['CASE_FOLDER' => $project->directory, 'CASE_STEP' => json_encode($step, JSON_THROW_ON_ERROR), 'CASE_API_KEY' => $step['settings']['api_key'] ?? 'none']);

        try {
            $fails = $server->request('GET', '/fails', ['Accept' => 'application/json']);
            $noMark = $server->request('GET', '/no-mark', ['Accept' => 'application/json']);
        } finally {
            $server->stop();
        }

        if ($fails['status'] !== Response::HTTP_INTERNAL_SERVER_ERROR) {
            throw new LogicException("The page that fails answered {$fails['status']}.");
        }

        return [
            'details' => str_contains($fails['body'], 'the text of the error'),
            'access' => match ($noMark['status']) {
                Response::HTTP_UNAUTHORIZED => 'closed',
                Response::HTTP_OK => 'open',
                default => throw new LogicException("The page with no mark answered {$noMark['status']}: {$noMark['body']}"),
            },
        ];
    }

    /** @param array<string, mixed> $step */
    private function application(array $step, TemporaryProject $project): RunningApplication
    {
        return Applications::start(...self::options($step, $project->directory) + ['logger' => $this]);
    }

    private function ask(RunningApplication $application, string $path, ?string $person = null): Response
    {
        $request = Request::create($path, parameters: $person === null ? [] : ['person' => $person], server: ['HTTP_ACCEPT' => 'application/json']);
        $response = $application->handle($request);
        $application->terminate($request, $response);

        return $response;
    }

    /** @param array<string, mixed> $step */
    private function write(array $step, TemporaryProject $project, Parts $parts): void
    {
        $develop = $step['only_to_develop'] ?? [];
        $names = array_column($step['parts'], 0);
        $parts->write(array_map(static fn (array $part): array => ['name' => $part[0], 'needs' => $part[1], 'open' => true]
            + (in_array($part[0], $develop, true) ? ['mark' => "#[\\Symfony\\Component\\DependencyInjection\\Attribute\\When('dev')]"] : []), $step['parts']));
        $home = in_array('home', $names, true) ? 'Home' : '\stdClass';
        // What one request keeps, in a service with the tag that asks for the reset.
        $parts->file('keeper', "#[\\Symfony\\Component\\DependencyInjection\\Attribute\\AutoconfigureTag('kernel.reset', ['method' => 'reset'])]\nfinal class Keeper implements \\Symfony\\Contracts\\Service\\ResetInterface\n{\n    public ?string \$person = null;\n\n    public function reset(): void\n    {\n        \$this->person = null;\n    }\n}");
        $parts->file('page', <<<PHP
            use Middag\\Framework\\Http\\Attribute\\Auth;
            use Symfony\\Component\\DependencyInjection\\Attribute\\Autowire;
            use Symfony\\Component\\HttpFoundation\\JsonResponse;
            use Symfony\\Component\\HttpFoundation\\Request;
            use Symfony\\Component\\Routing\\Attribute\\Route;

            final class Page
            {
                public function __construct(private Keeper \$keeper, #[Autowire('%case.title%')] private string \$title, #[Autowire('%env(default::CASE_API_KEY)%')] private ?string \$key, private ?{$home} \$home = null) {}

                #[Route('/', methods: ['GET'])]
                #[Auth(login: false)]
                public function show(Request \$request): JsonResponse
                {
                    if (\$request->query->has('person')) {
                        \$this->keeper->person = \$request->query->getString('person');
                    }

                    return new JsonResponse(['sees' => \$this->keeper->person, 'title' => \$this->title, 'built' => \$this->home === null ? 0 : \$this->home::\$count]);
                }

                #[Route('/no-mark', methods: ['GET'])]
                public function noMark(): JsonResponse
                {
                    return new JsonResponse([]);
                }

                #[Route('/fails', methods: ['GET'])]
                #[Auth(login: false)]
                public function fails(): JsonResponse
                {
                    throw new \\RuntimeException('the text of the error');
                }
            }
            PHP);
        mkdir("{$project->directory}/config");
        file_put_contents("{$project->directory}/config/services.php", "<?php\n\nreturn static function (\\Symfony\\Component\\DependencyInjection\\Loader\\Configurator\\ContainerConfigurator \$container): void {\n    \$container->parameters()->set('case.title', " . var_export($step['title'] ?? '', true) . ");\n};\n");
    }

    /** @return list<string> the files that a start left ready on the disk */
    private function filesOf(TemporaryProject $project): array
    {
        $folder = $project->directory . '/var/cache';

        return is_dir($folder) ? array_values(array_map(
            static fn (SplFileInfo $file): string => $file->getPathname(),
            array_filter(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)), false), static fn (SplFileInfo $file): bool => $file->isFile() && str_contains($file->getPathname(), '/container/')),
        )) : [];
    }

    /**
     * Every part can be fetched from outside, so one that the application does not
     * have was left out. The library says which ones in the log.
     *
     * @param array<string, mixed> $step
     *
     * @return list<string>
     */
    private function leftOut(array $step, RunningApplication $application, Parts $parts): array
    {
        $told = [];

        foreach ($this->lines as [$line, $context]) {
            if (str_contains($line, 'Left out in production')) {
                $told = array_map($parts->nameOf(...), explode(', ', $context['classes']));
            }
        }

        $missing = array_values(array_filter(array_column($step['parts'], 0), static fn (string $name): bool => !$application->container()->has($parts->classOf($name))));

        if ($told !== $missing) {
            throw new LogicException('The log says that it left out ' . json_encode($told) . ', and the application does not have ' . json_encode($missing) . '.');
        }

        return $missing;
    }

    /**
     * What the start told, in the words of the cases. What is not known stays as it is.
     *
     * @return list<string>
     */
    private function errors(Throwable $throwable, Parts $parts): array
    {
        $lines = preg_split('/\n- /', $throwable->getMessage()) ?: [];

        if (count($lines) > 1) {
            array_shift($lines);
        }

        return array_map(static fn (string $line): string => match (1) {
            preg_match('/service "([^"]+)": argument "\$\w+" of method "[^"]+" references (?:interface|class) "([^"]+)" but no such service exists\./', $line, $match) => $parts->nameOf($match[1]) . ' needs ' . $parts->nameOf($match[2]),
            preg_match('/^Circular reference detected .* path: "([^"]+)"/', $line, $match) => 'circle ' . implode(' > ', array_map($parts->nameOf(...), explode(' -> ', $match[1]))),
            preg_match('/^Nobody said the environment|^The "environment" option "[^"]+" is not dev, test, prod/', $line) => 'environment unknown',
            preg_match('/production does not start with the details of an error on/', $line) => 'debug in production',
            preg_match('/^The "accessDefault" option is Public but an "authenticator" is given/', $line) => 'access is closed by the code',
            preg_match('/^The "\w+" option is empty/', $line) => 'settings wrong',
            default => $line,
        }, $lines);
    }
}
