<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// Passes bytes to the server on 127.0.0.1:<upstream>. With a certificate it
// answers in TLS, in front of a server that speaks plain HTTP. With none it is
// an HTTP proxy: it takes `CONNECT host:port`, writes the line in the log, and
// opens the tunnel to the same server whatever the host is.
//
// Usage: relay.php <port> <upstream> <certificate or ''> <log>
[, $port, $upstream, $certificate, $log] = $argv;

$server = stream_socket_server('tcp://127.0.0.1:' . (int) $port, $errno, $errstr, \STREAM_SERVER_BIND | \STREAM_SERVER_LISTEN, stream_context_create('' === $certificate ? [] : ['ssl' => ['local_cert' => $certificate]]));

if (false === $server) {
    exit(1);
}

/** @var array<int, resource> $streams every open connection */
$streams = [];

/** @var array<int, resource> $other the other end of each tunnel, by the id of this one */
$other = [];

$close = static function (int $id) use (&$streams, &$other): void {
    $peer = isset($other[$id]) ? get_resource_id($other[$id]) : null;

    foreach (null === $peer ? [$id] : [$id, $peer] as $end) {
        if (isset($streams[$end])) {
            fclose($streams[$end]);
        }

        unset($streams[$end], $other[$end]);
    }
};

while (true) {
    $read = [-1 => $server] + $streams;
    $write = null;
    $except = null;

    if (!@stream_select($read, $write, $except, 60)) {
        exit(0);
    }

    foreach ($read as $id => $stream) {
        if (-1 === $id) {
            $client = @stream_socket_accept($server, 5);

            if (false === $client) {
                continue;
            }

            stream_set_timeout($client, 5);

            if ('' !== $certificate && true !== @stream_socket_enable_crypto($client, true, \STREAM_CRYPTO_METHOD_TLS_SERVER)) {
                fclose($client);

                continue;
            }

            if ('' === $certificate) {
                $line = trim((string) fgets($client));

                while ('' !== trim((string) fgets($client))) {
                    // The headers of CONNECT.
                }

                if (!str_starts_with($line, 'CONNECT ')) {
                    fclose($client);

                    continue;
                }

                file_put_contents($log, $line . "\n", \FILE_APPEND);
                fwrite($client, "HTTP/1.1 200 Connection established\r\n\r\n");
            }

            $target = stream_socket_client('tcp://127.0.0.1:' . (int) $upstream, $errno, $errstr, 5);

            if (false === $target) {
                fclose($client);

                continue;
            }

            foreach ([[$client, $target], [$target, $client]] as [$end, $peer]) {
                stream_set_blocking($end, false);
                $streams[get_resource_id($end)] = $end;
                $other[get_resource_id($end)] = $peer;
            }

            continue;
        }

        if (!isset($streams[$id])) {
            continue;
        }

        // Until it is empty: what TLS already decrypted does not wake the select.
        while (\is_string($bytes = @fread($stream, 8192)) && '' !== $bytes) {
            stream_set_blocking($other[$id], true);
            @fwrite($other[$id], $bytes);
            stream_set_blocking($other[$id], false);
        }

        if (feof($stream)) {
            $close($id);
        }
    }
}
