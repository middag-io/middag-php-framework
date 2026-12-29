<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Setting;

use Middag\Framework\Kernel\Bootstrap\EnvConfigResolver;

/**
 * Reads with the resolver that a standalone application receives: the variables
 * of the environment, and then what the application gives as a file.
 *
 * The library has no declaration of a setting. The type and the default are said
 * by who reads, so they are here, and nothing is refused. With no host there is
 * no screen, and `load` answers no `ok` when a case saves something there.
 */
final class SettingAdapter
{
    private EnvConfigResolver $resolver;

    /** @var list<string> */
    private array $variables = [];

    /** @param array<string, mixed> $suite */
    public function __construct(private readonly array $suite) {}

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function load(array $step): array
    {
        $this->clear();
        $sources = array_column($step['sources'], 1, 0);

        foreach ($sources['environment'] as $name => $value) {
            $this->variable(strtoupper($name), $value);
        }

        $file = array_filter($sources['file'], is_scalar(...));
        $this->resolver = new EnvConfigResolver(array_combine(array_map(strtoupper(...), array_keys($file)), array_map($this->text(...), array_values($file))));

        // What a person saved has nowhere to go, so this load is not the one of the case.
        return ['ok' => ($sources['screen'] ?? []) === [] ? true : null];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function value(array $step): array
    {
        $setting = $this->suite['settings'][$step['name']];
        $blank = $setting['blank'] ?? false;
        $origin = $this->resolver->origin($step['name'], allowEmpty: $blank);

        return [
            'value' => $this->typed($setting['type'], $this->resolver->get($step['name'], default: $this->text($setting['default'] ?? ''), allowEmpty: $blank)),
            'origin' => $origin->source->value,
            'overridden' => array_column($origin->overridden, 'value'),
        ];
    }

    public function clear(): void
    {
        foreach ($this->variables as $name) {
            unset($_ENV[$name]);
        }

        $this->variables = [];
    }

    private function variable(string $name, string $value): void
    {
        $_ENV[$name] = $value;
        $this->variables[] = $name;
    }

    private function text(mixed $value): string
    {
        return is_bool($value) ? ($value ? '1' : '0') : (is_array($value) ? implode(',', $value) : (string) $value);
    }

    private function typed(string $type, string $value): mixed
    {
        return match ($type) {
            'integer' => (int) $value,
            'boolean' => (bool) $value,
            'list' => $value === '' ? [] : explode(',', $value),
            default => $value,
        };
    }
}
