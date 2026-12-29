<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

return [
    'an old page is answered as a new one' => [
        ['src/Http/Inertia/InertiaResponse.php', "&& \$this->request->headers->get('X-Inertia-Version') !== \$page['version']", '&& false'],
        ['src/Http/EventListener/InertiaResponseListener.php', "&& \$request->headers->get('X-Inertia-Version') !== InertiaVersionManager::getVersion();", '&& false;'],
    ],
    'the save of an old page is refused' => [
        'by' => ['k09'],
        ['src/Http/EventListener/InertiaResponseListener.php', "return \$request->isMethod('GET')", 'return true'],
    ],
];
