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
        ["{$library}/Database/AfterCommitQueue.php", "    public function rollback(): void\n    {\n        array_pop(\$this->boundaries);", "    public function rollback(): void\n    {\n        \$this->commit();"],
    ],
    'the larger number of a filter runs first' => [
        ["{$library}/Kernel/Manager/HookManager.php", 'ksort($this->filters[$tag]);', 'krsort($this->filters[$tag]);'],
    ],
    'the failure of a listener does not reach who published' => [
        ["{$library}/Kernel/Container/LimitedEventDispatcher.php", 'return $this->inner->dispatch($event, $eventName);', "return \$this->inner->dispatch(\$event, \$eventName);\n        } catch (\\RuntimeException) {\n            return \$event;"],
    ],
];
