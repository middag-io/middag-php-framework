<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$listeners = 'src/Http/EventListener';

return [
    'the sites that may show the screen are not said' => [
        ["{$listeners}/SecurityHeadersListener.php", "'frame-ancestors ' . implode(' ', \$this->frameAncestors)", "'frame-ancestors *'"],
    ],
    'the browser may guess the type' => [
        ["{$listeners}/SecurityHeadersListener.php", "\$set('X-Content-Type-Options', 'nosniff');", ''],
    ],
    'the name of any site is repeated' => [
        ["{$listeners}/CorsListener.php", '$allowOrigin = $this->allowOrigin($cors, $request, $response);', "\$allowOrigin = \$request->headers->get('Origin'); \$response->headers->set('Access-Control-Allow-Origin', (string) \$allowOrigin);"],
    ],
    'a list reads the first page always' => [
        'by' => ['i06'],
        ['src/Persistence/Query/ListReader.php', 'null === $page || $page < 1 ? 1', 'true ? 1'],
    ],
    'an order that the list did not declare is taken' => [
        'by' => ['i06'],
        ['src/Persistence/Query/ListOrder.php', 'return [\'column\' => $this->current,', "return ['column' => 'secret',"],
    ],
    'a filter that the list did not declare is taken' => [
        'by' => ['i06'],
        ['vendor/middag-io/ui/src/Table/CrudBuilder.php', 'foreach ($keys as $key) {
            $value = $applied[$key] ?? null;', 'foreach (array_keys($applied) as $key) {
            $value = $applied[$key] ?? null;'],
    ],
];
