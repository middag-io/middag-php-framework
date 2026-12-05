#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Writes the hello world of the README into a directory: every fenced block
 * preceded by a `<!-- readme-hello-world: <path> -->` marker becomes the file
 * at <path> under the target directory. The `readme-hello-world` CI job and
 * the ReadmeHelloWorldTest run the result.
 *
 * Exit code 0 when the three files were written, 1 otherwise.
 *
 * Usage: php bin/readme-hello-world.php <readme> <target-directory>
 */

[$script, $readme, $target] = $argv + [null, null, null];

if (!is_string($readme) || !is_string($target) || !is_file($readme)) {
    fwrite(STDERR, "Usage: php bin/readme-hello-world.php <readme> <target-directory>\n");

    exit(1);
}

$markdown = (string) file_get_contents($readme);
preg_match_all('/<!-- readme-hello-world: (\S+) -->\R```[a-z]*\R(.*?)^```/ms', $markdown, $blocks, PREG_SET_ORDER);

$written = [];

foreach ($blocks as [, $path, $content]) {
    if (str_contains($path, '..') || str_starts_with($path, '/')) {
        fwrite(STDERR, sprintf("Refusing the path \"%s\".\n", $path));

        exit(1);
    }

    $file = rtrim($target, '/') . '/' . $path;

    if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0o777, true) && !is_dir(dirname($file))) {
        fwrite(STDERR, sprintf("Cannot create the directory of \"%s\".\n", $file));

        exit(1);
    }

    file_put_contents($file, $content);
    $written[] = $path;
}

sort($written);

if ($written !== ['composer.json', 'public/index.php', 'src/HelloController.php']) {
    fwrite(STDERR, sprintf("Expected composer.json, public/index.php and src/HelloController.php; found: %s.\n", implode(', ', $written) ?: 'none'));

    exit(1);
}

echo implode("\n", $written), "\n";
