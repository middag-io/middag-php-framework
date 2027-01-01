<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

return [
    'the text of a page is written as it came' => [
        ['src/Http/Inertia/InertiaResponse.php', 'JSON_UNESCAPED_SLASHES | JSON_HEX_TAG |', 'JSON_UNESCAPED_SLASHES |'],
    ],
    'the page data that goes in an attribute is written as it came' => [
        'by' => ['u09'],
        ['src/Http/Inertia/InertiaResponse.php', "\$attr = htmlspecialchars((string) \$json, ENT_QUOTES, 'UTF-8');", '$attr = (string) $json;'],
    ],
    'the address of a script is let through' => [
        'by' => ['u10', 'u13'],
        ['vendor/middag-io/ui/src/Shared/UrlSchemeGuard.php', "['javascript:', 'data:', 'vbscript:']", "['data:', 'vbscript:']"],
    ],
];
