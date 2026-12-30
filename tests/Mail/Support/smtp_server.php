<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// An SMTP server that refuses every recipient whose address begins with "no-",
// asks to try later for "later-", leaves after a second "leave-", says that it
// takes addresses that are not ASCII, and writes in the log each command and the subject of each message it takes.
//
// With "no-login" it refuses every user, and with "leaves" it leaves when the
// message begins, with no answer.
//
// Usage: smtp_server.php <port> <log> [no-login|leaves]
[, $port, $log] = $argv;
$mode = $argv[3] ?? '';

$server = stream_socket_server('tcp://127.0.0.1:' . (int) $port);

if (false === $server) {
    exit(1);
}

while (false !== ($client = @stream_socket_accept($server, 60))) {
    stream_set_timeout($client, 10);
    fwrite($client, "220 test\r\n");
    $leaves = 0;

    while (false !== ($line = fgets($client))) {
        $line = rtrim($line, "\r\n");
        file_put_contents($log, $line . "\n", \FILE_APPEND);

        if ('DATA' === $line) {
            fwrite($client, "354 go\r\n");

            while (false !== ($content = fgets($client)) && ".\r\n" !== $content) {
                if (str_starts_with($content, 'Subject: ')) {
                    file_put_contents($log, $content, \FILE_APPEND);
                }
            }

            fwrite($client, "250 taken\r\n");

            continue;
        }

        if ('leaves' === $mode && str_starts_with($line, 'MAIL FROM')) {
            break;
        }

        if (str_starts_with($line, 'RCPT TO:<leave-') && 2 === ++$leaves) {
            fwrite($client, "421 bye\r\n");

            break;
        }

        fwrite($client, match (true) {
            'no-login' === $mode && str_starts_with($line, 'EHLO') => "250-test\r\n250 AUTH PLAIN\r\n",
            str_starts_with($line, 'AUTH') => "535 5.7.8 shop-user of ana@example.org: not accepted\r\n",
            str_starts_with($line, 'EHLO') => "250-test\r\n250 SMTPUTF8\r\n",
            str_starts_with($line, 'RCPT TO:<later-') => "452 4.5.3 too many recipients\r\n",
            str_starts_with($line, 'RCPT TO:<leave-') => "550 5.1.1 unknown\r\n",
            1 === preg_match('/^RCPT TO:<(no-.*)>$/', $line, $match) => '550 5.1.1 <' . $match[1] . ">: user unknown\r\n",
            'MAIL FROM:<refused@example.com>' === $line => "553 5.7.1 <refused@example.com>: sender refused\r\n",
            'QUIT' === $line => "221 bye\r\n",
            default => "250 ok\r\n",
        });
    }

    fclose($client);
}
