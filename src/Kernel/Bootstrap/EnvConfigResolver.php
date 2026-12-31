<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel\Bootstrap;

use Middag\Framework\Kernel\ConfigOrigin;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\Framework\Kernel\Enum\ConfigSource;

/**
 * Default ConfigResolver for standalone deployments.
 *
 * Resolution order: $_ENV[KEY_ENTITY] → overrides[KEY_ENTITY] → $_ENV[KEY] →
 * overrides[KEY] → default.
 *
 * Keys are uppercased and entity slugs appended as `_SLUG` suffix.
 * Suitable for 12-factor apps using dotenv or container env vars.
 * `origin()` answers `Environment` for a variable and `File` for an override.
 *
 * @api
 */
final readonly class EnvConfigResolver implements ConfigResolverInterface
{
    /**
     * @param array<string, string> $overrides In-memory key=value fallbacks
     */
    public function __construct(private array $overrides = []) {}

    public function get(string $key, ?string $entitySlug = null, string $default = '', bool $allowEmpty = false): string
    {
        return $this->found($key, $entitySlug, $allowEmpty)[0]['value'] ?? $default;
    }

    public function origin(string $key, ?string $entitySlug = null, bool $allowEmpty = false): ConfigOrigin
    {
        $found = $this->found($key, $entitySlug, $allowEmpty);

        if ($found === []) {
            return new ConfigOrigin(ConfigSource::Default);
        }

        $sources = array_unique(array_column($found, 'source'), SORT_REGULAR);

        return new ConfigOrigin($found[0]['source'], $found[0]['name'], array_slice($sources, 1));
    }

    public function has(string $key, ?string $entitySlug = null): bool
    {
        return $this->get($key, $entitySlug) !== '';
    }

    /**
     * Every value held for the key, the one that wins first.
     *
     * @return list<array{source: ConfigSource, name: string, value: string}>
     */
    private function found(string $key, ?string $entitySlug, bool $allowEmpty): array
    {
        $global = strtoupper($key);
        $names = $entitySlug !== null ? [$global . '_' . strtoupper($entitySlug), $global] : [$global];
        $found = [];

        foreach ($names as $name) {
            foreach ([[ConfigSource::Environment, $_ENV], [ConfigSource::File, $this->overrides]] as [$source, $values]) {
                $value = $values[$name] ?? null;

                if ($value !== null && ($allowEmpty || (string) $value !== '')) {
                    $found[] = ['source' => $source, 'name' => $name, 'value' => (string) $value];
                }
            }
        }

        return $found;
    }
}
