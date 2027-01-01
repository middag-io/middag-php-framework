<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$kernel = 'src/Kernel';

return [
    'the order is the one of the list, whoever needs whom' => [
        ["{$kernel}/Module/ModuleLoader.php", '$this->ordered = $errors->attempt(fn (): array => $this->sort($byName));', '$this->ordered = array_values($byName);'],
    ],
    'who needs a module that failed starts' => [
        ["{$kernel}/ContainerFactory.php", '$missing = array_values(array_intersect($module->getDependencies(), $off));', '$missing = [];'],
    ],
    'a module of the application that fails is isolated' => [
        ["{$kernel}/Bootstrap/BootIsolateFailurePolicy.php", '$stops = $ours && !$this->isolateOurs;', '$stops = false;'],
    ],
    'the way of a circle is told twice' => [
        'by' => ['m03'],
        ["{$kernel}/Module/ModuleLoader.php", '$cycle = [...\array_slice($path, (int) array_search($name, $path, true)), $name];', '$cycle = [...$path, ...$path, $name];'],
    ],
];
