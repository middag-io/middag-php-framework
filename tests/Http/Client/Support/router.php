<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$log = getenv('MFW_LOG');
$uri = (string) $_SERVER['REQUEST_URI'];
$path = (string) parse_url($uri, \PHP_URL_PATH);
parse_str((string) parse_url($uri, \PHP_URL_QUERY), $query);

if (false !== $log && '' !== $log) {
    file_put_contents($log, $_SERVER['REQUEST_METHOD'] . ' ' . $path . ' host=' . ($_SERVER['HTTP_HOST'] ?? '') . "\n", \FILE_APPEND | \LOCK_EX);
}

if ('/echo' === $path) {
    header('Content-Type: application/json');
    echo json_encode([
        'method' => $_SERVER['REQUEST_METHOD'],
        'headers' => array_change_key_case(getallheaders()),
        'body' => file_get_contents('php://input'),
    ]);

    return true;
}

if ('/silent' === $path) {
    sleep(3);

    return true;
}

if ('/drip' === $path) {
    header('Content-Length: 1000');

    for ($i = 0; $i < 60; ++$i) {
        echo '.';
        flush();
        usleep(200_000);
    }

    return true;
}

if ('/redirect' === $path) {
    http_response_code((int) ($query['code'] ?? 302));
    header('Location: ' . $query['to']);

    return true;
}

if (1 === preg_match('#^/status/(\d+)$#', $path, $m)) {
    http_response_code((int) $m[1]);
    echo 'status ' . $m[1];

    return true;
}

if ('/flaky' === $path) {
    $counter = $log . '-flaky-' . preg_replace('/\W/', '', (string) $query['id']);
    $count = is_file($counter) ? (int) file_get_contents($counter) : 0;
    file_put_contents($counter, (string) ($count + 1));

    if ($count < (int) ($query['times'] ?? 1)) {
        http_response_code((int) ($query['fail'] ?? 503));

        if (isset($query['retry_after'])) {
            header('Retry-After: ' . $query['retry_after']);
        }

        echo 'failing';

        return true;
    }

    echo 'recovered';

    return true;
}

echo 'ok';

return true;
