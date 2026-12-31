<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

/*
 * Asks Composer for this framework together with the adapters that it does not
 * run with, the ones that `conflict` in composer.json names, and fails when
 * Composer accepts one. It downloads the metadata of Packagist and installs
 * nothing.
 *
 * For each adapter:
 *
 * 1. every published version below the floor is refused, the 1.x included;
 * 2. the last one below the floor is refused by `conflict`, and by nothing else:
 *    with that line taken away, Composer accepts the same pair;
 * 3. the version that is known to break, {@see BROKEN}, is refused by `conflict`:
 *    the two above follow the floor, and do not see one that is too low;
 * 4. the adapter as the root package, read as 1.0.0, is accepted. Dependabot
 *    reads it so, because the adapters declare no version.
 *
 * Usage: php bin/adapter-conflict.php
 */

const FRAMEWORK = 'middag-io/framework';

/** A version of each adapter that breaks with this framework. It is a fact, so the floor does not move it. */
const BROKEN = ['middag-io/moodle' => '2.0.0-rc.38', 'middag-io/wordpress' => '2.0.0-rc.26'];

/**
 * @param array<string, mixed> $framework the composer.json of the framework to offer
 * @param array<string, mixed> $root      what the root package adds to its own
 *
 * @return array{bool, string} if Composer found a set, and what it said
 */
function resolve(array $framework, array $root): array
{
    $directory = sys_get_temp_dir() . '/adapter-conflict-' . bin2hex(random_bytes(6));
    mkdir($directory . '/framework', recursive: true);
    file_put_contents($directory . '/framework/composer.json', json_encode($framework, JSON_THROW_ON_ERROR));
    file_put_contents($directory . '/composer.json', json_encode($root + [
        'name' => 'middag-io/adapter-conflict',
        'minimum-stability' => 'dev',
        'prefer-stable' => true,
        'repositories' => [[
            'type' => 'path',
            'url' => $directory . '/framework',
            'options' => ['versions' => [FRAMEWORK => '2.0.0-rc.999']],
        ]],
        'config' => ['allow-plugins' => false],
    ], JSON_THROW_ON_ERROR));

    exec(sprintf(
        'composer update --working-dir=%s --no-install --no-audit --no-interaction --no-progress --ignore-platform-reqs 2>&1',
        escapeshellarg($directory),
    ), $output, $status);

    foreach (['/framework/composer.json', '/composer.json', '/composer.lock'] as $file) {
        if (is_file($directory . $file)) {
            unlink($directory . $file);
        }
    }
    rmdir($directory . '/framework');
    rmdir($directory);

    $said = implode("\n", $output);

    // Another failure, such as no network, is not a refusal.
    if ($status !== 0 && !str_contains($said, 'could not be resolved to an installable set of packages')) {
        fwrite(STDERR, $said . "\n");

        exit(2);
    }

    return [$status === 0, $said];
}

$failed = false;
$check = static function (bool $holds, string $what, string $said) use (&$failed): void {
    echo($holds ? 'ok    ' : 'FAIL  ') . $what . "\n";

    if (!$holds) {
        $failed = true;
        echo $said . "\n";
    }
};

/** @var array<string, mixed> $framework */
$framework = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
unset($framework['require-dev'], $framework['scripts']);

foreach (BROKEN as $adapter => $broken) {
    if (preg_match('/^>1\.0\.0 <(\S+)$/', (string) ($framework['conflict'][$adapter] ?? ''), $match) !== 1) {
        $check(false, $adapter . ' has a conflict in the form ">1.0.0 <floor"', '');

        continue;
    }

    $below = '<' . $match[1];
    $open = $framework;
    unset($open['conflict'][$adapter]);

    [$found, $said] = resolve($framework, ['require' => [FRAMEWORK => '2.0.0-rc.999', $adapter => $below]]);
    $check(!$found, sprintf('%s %s is refused, every version', $adapter, $below), $said);

    [$found, $said] = resolve($framework, ['require' => [FRAMEWORK => '2.0.0-rc.999', $adapter => '>=2.0.0-rc.1 ' . $below]]);
    $check(!$found && str_contains($said, 'conflicts with ' . $adapter), sprintf('%s %s, a candidate, is refused by the conflict', $adapter, $below), $said);

    [$found, $said] = resolve($framework, ['require' => [FRAMEWORK => '2.0.0-rc.999', $adapter => $broken]]);
    $check(!$found && str_contains($said, 'conflicts with ' . $adapter), sprintf('%s %s, known to break, is refused by the conflict', $adapter, $broken), $said);

    [$found, $said] = resolve($open, ['require' => [FRAMEWORK => '2.0.0-rc.999', $adapter => '>=2.0.0-rc.1 ' . $below]]);
    $check($found, sprintf('%s %s, a candidate, is accepted with no conflict', $adapter, $below), $said);

    [$found, $said] = resolve($framework, ['require' => [FRAMEWORK => '2.0.0-rc.999', $adapter => '^1.0']]);
    $check(!$found, sprintf('%s ^1.0 is refused', $adapter), $said);

    [$found, $said] = resolve($framework, ['name' => $adapter, 'version' => '1.0.0', 'require' => [FRAMEWORK => '^2.0.0-rc.1']]);
    $check($found, sprintf('%s as the root package, read as 1.0.0, is accepted', $adapter), $said);
}

exit($failed ? 1 : 0);
