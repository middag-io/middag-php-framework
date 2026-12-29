<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Modules;

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Bootstrap\BootIsolateFailurePolicy;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Injection\Parts;
use Psr\Log\AbstractLogger;
use Stringable;
use Throwable;

/**
 * Writes the modules that a case describes as the classes of a standalone
 * application, gives it the closed list, and starts it. `on` is the order in
 * which they booted, and `off` what the log says.
 */
final class ModulesAdapter extends AbstractLogger
{
    /** @var list<string> the modules that booted, in order */
    public static array $on = [];

    /** @var list<array{string, array<string, mixed>}> */
    private array $lines = [];

    public function __construct(private readonly string $folder) {}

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
        self::$on = [];
        // What the library tells before it has the log of the application goes to the one of PHP.
        $before = ini_set('error_log', "{$this->folder}/php.log");
        $parts = new Parts($this->folder);
        $classes = [];
        $outside = [];

        foreach ($step['modules'] as $index => $module) {
            // Each module has a namespace of its own, as the library asks. Two may have one name.
            $namespace = "{$parts->namespace}\\Module{$index}";
            $classes[] = $class = $namespace . '\CaseModule';
            mkdir("{$this->folder}/src/Module{$index}");
            file_put_contents("{$this->folder}/src/Module{$index}/CaseModule.php", "<?php\n\nnamespace {$namespace};\n\n{$this->code($module)}\n");

            if ($module['outside'] ?? false) {
                $outside[] = $class;
            }
        }

        try {
            Applications::start(
                projectDir: $this->folder,
                debug: false,
                authenticator: NoAuthenticator::None,
                accessDefault: AccessDefault::Public,
                environment: 'prod',
                trustedHosts: ['^localhost$'],
                logger: $this,
                modules: $classes,
                failurePolicy: new BootIsolateFailurePolicy($this, thirdParty: $outside),
            );
        } catch (Throwable $throwable) {
            return ['ok' => false] + $this->told($throwable);
        } finally {
            ini_set('error_log', (string) $before);
        }

        return ['ok' => true, 'on' => self::$on, 'off' => $this->off()];
    }

    /**
     * The library has no word for `optional`: a listed module is required, or
     * answers by itself that it is off.
     *
     * @param array<string, mixed> $module
     */
    private function code(array $module): string
    {
        $needs = var_export($module['needs'] ?? [], true);
        $boot = $module['fails'] ?? false
            ? "throw new \\RuntimeException('It does not start.');"
            : '\\' . self::class . "::\$on[] = '{$module['name']}';";

        return "final class CaseModule extends \\Middag\\Framework\\Kernel\\Module\\AbstractModule\n{\n    protected const MODULE_IDNUMBER = '{$module['name']}';\n    protected const REQUIRES = {$needs};\n\n    public function boot(): void\n    {\n        {$boot}\n    }\n}";
    }

    /** @return array{code: string, who?: list<string>} */
    private function told(Throwable $error): array
    {
        $message = $error->getMessage();

        if (preg_match('/dependency cycle: (.+)\.$/', $message, $match) === 1) {
            return ['code' => 'module_circular', 'who' => array_values(array_unique(explode(' -> ', $match[1])))];
        }

        if (preg_match('/share the name "([^"]+)"/', $message, $match) === 1) {
            return ['code' => 'module_repeated', 'who' => [$match[1]]];
        }

        if (preg_match('/^The module "([^"]+)" depends on "([^"]+)", which no listed module provides/', $message, $match) === 1) {
            return ['code' => 'module_missing', 'who' => [$match[2], $match[1]]];
        }

        foreach ($this->lines as [$line, $context]) {
            if (str_contains($line, 'failed to boot and stopped the start')) {
                return ['code' => 'module_failed', 'who' => [$context['module']]];
            }
        }

        return ['code' => $message];
    }

    /** @return array<string, string> */
    private function off(): array
    {
        $off = [];

        foreach ($this->lines as [$line, $context]) {
            if (str_contains($line, 'failed to boot and was isolated')) {
                $off[$context['module']] = 'failed';
            } elseif (str_contains($line, 'was left off: it needs')) {
                $off[$context['module']] = 'needs ' . $context['missing'];
            }
        }

        preg_match_all('/Module "([^"]+)" was left off: it needs "([^"]+)"/', (string) @file_get_contents("{$this->folder}/php.log"), $told, PREG_SET_ORDER);

        foreach ($told as [, $module, $missing]) {
            $off[$module] = "needs {$missing}";
        }

        return $off;
    }
}
