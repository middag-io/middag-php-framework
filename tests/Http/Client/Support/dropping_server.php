<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// A server that keeps its connections open, writes `METHOD /path connection=N`
// for each request it receives, and closes the connection with no answer on
// /drop, as a server that restarts does. /redirect answers 307 to /drop.
$server = stream_socket_server('tcp://127.0.0.1:' . (int) $argv[1], $errno, $errstr);

if (false === $server) {
    exit(1);
}

/** @var array<int, resource> $connections */
$connections = [];
$buffers = [];
$number = 0;

while (true) {
    $read = [-1 => $server] + $connections;
    $write = null;
    $except = null;

    if (!@stream_select($read, $write, $except, 30)) {
        exit(0);
    }

    foreach ($read as $id => $stream) {
        if (-1 === $id) {
            $connections[++$number] = stream_socket_accept($server);
            $buffers[$number] = '';

            continue;
        }

        $bytes = fread($stream, 8192);

        if ('' === $bytes || false === $bytes) {
            fclose($stream);
            unset($connections[$id], $buffers[$id]);

            continue;
        }

        $buffers[$id] .= $bytes;
        $parts = explode("\r\n\r\n", $buffers[$id], 2);
        $length = preg_match('/^Content-Length: (\d+)/mi', $parts[0], $match) ? (int) $match[1] : 0;

        if (!isset($parts[1]) || strlen($parts[1]) < $length) {
            continue;
        }

        $buffers[$id] = '';
        [$method, $path] = explode(' ', $parts[0]);
        file_put_contents($argv[2], $method . ' ' . $path . ' connection=' . $id . "\n", \FILE_APPEND);

        if ('/drop' === $path) {
            fclose($stream);
            unset($connections[$id], $buffers[$id]);

            continue;
        }

        fwrite($stream, '/redirect' === $path
            ? "HTTP/1.1 307 Temporary Redirect\r\nLocation: /drop\r\nContent-Length: 0\r\n\r\n"
            : "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
    }
}
