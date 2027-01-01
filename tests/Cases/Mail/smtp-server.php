<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// A mail server of the test: php smtp-server.php <file> [silent]. It says its port,
// writes one line of JSON for each message that it takes, and refuses
// nobody@school.example. A silent one takes the message and does not answer.

[, $file, $mode] = $argv + [2 => ''];
$server = stream_socket_server('tcp://127.0.0.1:0');
echo parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT), "\n";

while ($client = stream_socket_accept($server, 60)) {
    $say = static fn (string $line): false|int => @fwrite($client, $line . "\r\n");
    $to = [];
    $say('220 test');

    while (($line = fgets($client)) !== false) {
        $verb = strtoupper(substr($line, 0, 4));

        if ($verb === 'RCPT') {
            preg_match('/<(.*)>/', $line, $match);

            if ($match[1] === 'nobody@school.example') {
                $say("550 5.1.1 <{$match[1]}> does not exist");

                continue;
            }
            $to[] = $match[1];
        }

        if ($verb === 'QUIT') {
            $say('221 bye');

            break;
        }

        if ($verb !== 'DATA') {
            $say('250 ok');

            continue;
        }

        $say('354 go on');
        $data = '';

        while (($part = fgets($client)) !== false && $part !== ".\r\n") {
            $data .= $part;
        }
        file_put_contents($file, json_encode(['to' => $to, 'data' => $data]) . "\n", FILE_APPEND | LOCK_EX);
        $to = [];

        if ($mode === 'silent') {
            // Until the client gives up, and no longer than what a test waits.
            stream_set_timeout($client, 5);
            fgets($client);

            break;
        }
        $say('250 taken');
    }
    fclose($client);
}
