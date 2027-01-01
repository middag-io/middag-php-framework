<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Call;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The network that a case describes, in the place of curl: it connects where it
 * is told to, stops at the limit that it receives, and counts what arrived.
 */
final class Network
{
    /** @var list<string> */
    public array $arrived = [];

    /** @var list<string> */
    public array $credentialSeenBy = [];

    public int $happened = 0;

    /** @var array<string, int> how many times each name was asked for */
    private array $resolved = [];

    /** @var array<string, true> the keys that the other system already knows */
    private array $keys = [];

    /**
     * @param array<string, list<list<string>|string>>  $names
     * @param array<string, list<array<string, mixed>>> $answers
     */
    public function __construct(private readonly array $names, private array $answers, private readonly ?string $credential) {}

    /** @return list<string> */
    public function resolve(string $name): array
    {
        $addresses = $this->names[$name] ?? [];

        if (!is_array($addresses[0] ?? null)) {
            return $addresses;
        }

        // A name that answers something else each time.
        $turn = $this->resolved[$name] = ($this->resolved[$name] ?? -1) + 1;

        return $addresses[min($turn, count($addresses) - 1)];
    }

    /** @param array<string, mixed> $options */
    public function answer(string $method, string $url, array $options): MockResponse
    {
        $parts = parse_url($url) + ['path' => '/'];
        $host = trim($parts['host'], '[]');
        $address = $options['resolve'][$host] ?? (filter_var($host, FILTER_VALIDATE_IP) ? $host : $this->resolve($host)[0] ?? '');
        $key = "{$method} {$parts['scheme']}://{$parts['host']}{$parts['path']}";
        $answers = $this->answers[$key] ?? [['status' => 200]];
        $answer = $answers[0];

        if (count($answers) > 1) {
            array_shift($this->answers[$key]);
        }

        $start = CaseTime::$microseconds / 1e6;

        if (($answer['fails'] ?? '') === 'before_sent') {
            // As curl says it: there was no connection.
            return new MockResponse('', ['error' => 'Failed to connect', 'primary_ip' => '', 'connect_time' => 0.0, 'start_time' => $start]);
        }

        $headers = implode("\n", $options['headers'] ?? []);
        $this->arrive($method, $host, $parts['path'], $address, $headers, $answer['arrives'] ?? 1);

        $takes = ($answer['takes_ms'] ?? 0) * 1000;
        $limit = (int) round(($options['max_duration'] ?? 0) * 1e6);
        $info = ['primary_ip' => $address, 'connect_time' => 0.001, 'start_time' => $start];

        if ($limit > 0 && $takes >= $limit) {
            CaseTime::$microseconds += $limit;

            return new MockResponse('', $info + ['error' => 'Max duration was reached', 'total_time' => $limit / 1e6]);
        }

        CaseTime::$microseconds += $takes;
        $info['total_time'] = $takes / 1e6;

        if (isset($answer['fails'])) {
            return new MockResponse('', $info + ['error' => 'The connection closed with no answer']);
        }

        $body = ($answer['shape'] ?? 'expected') === 'expected' ? '{}' : '<html>';

        return new MockResponse(isset($answer['bytes']) ? str_repeat('x', $answer['bytes']) : $body, $info + [
            'http_code' => $answer['status'],
            'response_headers' => array_filter(['location' => $answer['location'] ?? null, 'retry-after' => isset($answer['retry_after']) ? (string) $answer['retry_after'] : null]),
        ]);
    }

    private function arrive(string $method, string $host, string $path, string $address, string $headers, int $times): void
    {
        $key = preg_match('/^Idempotency-Key: (.+)$/mi', $headers, $match) === 1 ? $match[1] : null;

        for ($time = 0; $time < $times; ++$time) {
            $this->arrived[] = "{$method} {$host}{$path} at {$address}";

            // The other system does once what has the same key.
            if ($key === null || !isset($this->keys[$key])) {
                ++$this->happened;
            }

            if ($key !== null) {
                $this->keys[$key] = true;
            }
        }

        if ($this->credential !== null && str_contains($headers, $this->credential)) {
            $this->credentialSeenBy[] = $host;
        }
    }
}
