<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases;

use Composer\InstalledVersions;

/** One file of `middag-io/test-cases`: the cases of a set, and what they share. */
final readonly class CaseSet
{
    /** @param array<string, mixed> $suite the whole file */
    private function __construct(public array $suite) {}

    public static function named(string $name): self
    {
        return new self(json_decode((string) file_get_contents(self::folder() . "/{$name}-cases.json"), true, 512, JSON_THROW_ON_ERROR));
    }

    public static function folder(): string
    {
        return InstalledVersions::getInstallPath('middag-io/test-cases') . '/cases';
    }

    /** @return array<string, array<string, mixed>> each case, by its code: the first word of its name */
    public function cases(): array
    {
        return array_column(array_map(static fn (array $case): array => [strtok($case['name'], ' '), $case], $this->suite['cases']), 1, 0);
    }
}
