<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$server = stream_socket_server('tcp://127.0.0.1:' . (int) $argv[1], $errno, $errstr);

if (false === $server) {
    exit(1);
}

while (false !== ($connection = @stream_socket_accept($server, 30))) {
    fread($connection, 8192);
    file_put_contents($argv[2], "connection\n", \FILE_APPEND);
    fclose($connection);
}
