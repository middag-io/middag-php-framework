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

use Composer\Autoload\ClassLoader;

/**
 * Writes the parts that a case describes as the classes of a small application:
 * each one says in its constructor what it needs, and nothing else.
 *
 * `made` is what a part was made with, and `$count` how many times it was made.
 */
final readonly class Parts
{
    public string $namespace;

    /** @param string $project the folder of the application, with its `composer.json` */
    public function __construct(private string $project)
    {
        $this->namespace = 'Middag\Framework\Tests\Cases\Injection\App\src\Case' . bin2hex(random_bytes(6));
        @mkdir("{$project}/src");
        $composer = json_decode((string) file_get_contents("{$project}/composer.json"), true, 512, JSON_THROW_ON_ERROR);
        $composer['autoload'] = ['psr-4' => [$this->namespace . '\\' => 'src/']];
        file_put_contents("{$project}/composer.json", json_encode($composer, JSON_THROW_ON_ERROR));

        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $loader->addPsr4($this->namespace . '\\', "{$project}/src");
        }
    }

    /**
     * A name with no part becomes an interface that nobody implements.
     *
     * @param list<array{name: string, needs: list<string>, provides?: string, open?: bool, mark?: string}> $parts
     * @param array<string, string>                                                                         $chosen the name, and the part that serves it
     */
    public function write(array $parts, array $chosen = []): void
    {
        $contracts = array_column($parts, 'provides');

        foreach ($parts as $part) {
            foreach ($part['needs'] as $need) {
                $contracts[] = rtrim($need, '?');
            }
        }

        foreach (array_diff(array_unique($contracts), array_column($parts, 'name')) as $name) {
            $this->file($name, 'interface ' . $this->short($name) . ' {}');
        }

        foreach ($parts as $part) {
            $this->part($part, $chosen);
        }
    }

    /** A class that takes the place of a part, and a facade, which is how a test names what it replaces. */
    public function writeReplacement(string $name, string $by, bool $exists): void
    {
        $parent = $exists ? ' extends ' . $this->short($name) : '';
        $this->file($by, "#[\\Symfony\\Component\\DependencyInjection\\Attribute\\Exclude]\nclass {$this->short($by)}{$parent}\n{\n    public string \$made = '{$by}';\n\n    public function __construct() {}\n}");
        $this->file($name . '_facade', "final class {$this->short($name)}Facade extends \\" . InjectionAdapter::$facadeBase . "\n{\n    public static function getFacadeAccessor(): string\n    {\n        return {$this->short($name)}::class;\n    }\n}");
    }

    /** @return class-string */
    public function classOf(string $name): string
    {
        return $this->namespace . '\\' . $this->short($name);
    }

    /** The name that the case gives to a class. */
    public function nameOf(string $class): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', substr($class, (int) strrpos('\\' . $class, '\\'))));
    }

    public function file(string $name, string $code): void
    {
        file_put_contents("{$this->project}/src/{$this->short($name)}.php", "<?php\n\nnamespace {$this->namespace};\n\n{$code}\n");
    }

    /**
     * @param array{name: string, needs: list<string>, provides?: string, open?: bool, mark?: string} $part
     * @param array<string, string>                                                                   $chosen
     */
    private function part(array $part, array $chosen): void
    {
        $parameters = [];
        $made = [];

        foreach ($part['needs'] as $need) {
            $name = rtrim($need, '?');
            $optional = $need !== $name;
            $parameters[] = ($optional ? '?' : '') . $this->short($name) . " \${$name}" . ($optional ? ' = null' : '');
            $made[] = "(\${$name}->made ?? 'nothing')";
        }

        $marks = [
            // What receives from the host says so, with the tag of the library.
            ...($part['open'] ?? false ? ["#[\\Symfony\\Component\\DependencyInjection\\Attribute\\AutoconfigureTag('middag.host_entry')]"] : []),
            ...(($chosen[$part['provides'] ?? ''] ?? null) === $part['name'] ? ["#[\\Symfony\\Component\\DependencyInjection\\Attribute\\AsAlias({$this->short($part['provides'])}::class)]"] : []),
            ...(isset($part['mark']) ? [$part['mark']] : []),
        ];
        $text = "'{$part['name']}'" . ($made === [] ? '' : " . '(' . " . implode(" . ', ' . ", $made) . " . ')'");
        $implements = isset($part['provides']) ? ' implements ' . $this->short($part['provides']) : '';

        $this->file($part['name'], implode("\n", [
            ...$marks,
            "class {$this->short($part['name'])}{$implements}",
            '{',
            '    public static int $count = 0;',
            '',
            '    public string $made;',
            '',
            '    public function __construct(' . implode(', ', $parameters) . ')',
            '    {',
            '        ++self::$count;',
            "        \$this->made = {$text};",
            '    }',
            '}',
        ]));
    }

    private function short(string $name): string
    {
        return str_replace('_', '', ucwords($name, '_'));
    }
}
