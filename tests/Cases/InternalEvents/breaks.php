<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$library = 'src';

return [
    'the work after the commit runs also when it was undone' => [
        ["{$library}/Database/AfterCommitQueue.php", "    public function rollback(): void\n    {\n        \$work = array_pop(\$this->boundaries);", "    public function rollback(): void\n    {\n        \$this->commit();\n        \$work = null;"],
    ],
    'the larger number of a filter runs first' => [
        ["{$library}/Kernel/Manager/HookManager.php", 'ksort($this->filters[$tag]);', 'krsort($this->filters[$tag]);'],
    ],
    'the failure of a listener does not reach who published' => [
        ["{$library}/Kernel/Container/LimitedEventDispatcher.php", 'return $this->inner->dispatch($event, $eventName);', "return \$this->inner->dispatch(\$event, \$eventName);\n        } catch (\\RuntimeException) {\n            return \$event;"],
    ],
    'a circle is stopped too early' => [
        'by' => ['s08'],
        ["{$library}/Kernel/Container/LimitedEventDispatcher.php", 'public const int MAX_DEPTH = 16;', 'public const int MAX_DEPTH = 3;'],
    ],
    'the filter that returned nothing has no name' => [
        'by' => ['s12'],
        ["{$library}/Kernel/Manager/HookManager.php", "['callback' => \$name, 'tag' => \$tag],", "['callback' => '', 'tag' => \$tag],"],
    ],
];
