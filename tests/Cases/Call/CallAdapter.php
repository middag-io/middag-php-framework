<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Call;

use Closure;
use Middag\Framework\Http\Client\AnswerTooLargeException;
use Middag\Framework\Http\Client\DefaultDestinationGuard;
use Middag\Framework\Http\Client\SingleDeliveryHttpClient;
use Middag\Framework\Http\Client\UnknownOutcomeException;
use Middag\Framework\Http\HttpClientFactory;
use ReflectionMethod;
use ReflectionParameter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * Makes the calls with the client of {@see HttpClientFactory}, repeats included,
 * over the network of the case.
 *
 * The factory has no place for a network, so its two private steps are called by
 * reflection, as the tests of the library do: nothing of the stack is copied here.
 */
final readonly class CallAdapter
{
    /**
     * @param array<string, mixed> $suite
     * @param array<string, mixed> $case
     */
    public function __construct(private array $suite, private array $case, private ?Closure $client = null) {}

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function call(array $step): array
    {
        $network = new Network(($this->case['net']['names'] ?? []) + $this->suite['names'], $this->case['net']['answers'] ?? [], $step['credential'] ?? null);
        $start = CaseTime::$microseconds;
        $options = ['headers' => array_filter([
            'Authorization' => isset($step['credential']) ? 'Bearer ' . $step['credential'] : null,
            'Idempotency-Key' => $step['key'] ?? null,
        ])];

        if (isset($step['limit_ms'])) {
            $options['max_duration'] = $step['limit_ms'] / 1000;
        }

        if (isset($step['max_bytes'])) {
            $options['extra']['max_bytes'] = $step['max_bytes'];
        }

        if (isset($step['follows_to'])) {
            $options['extra']['redirect_origins'] = $step['follows_to'];
        }

        if ($step['method'] !== 'GET') {
            $options['body'] = '{}';
        }

        if (isset($step['repeated_by'])) {
            $options['max_retries'] = 0;
        }

        $response = null;

        try {
            $response = $this->client($network)->request($step['method'], $step['to'], $options);
            $status = $response->getStatusCode();
            $response->getContent(false);

            // The library gives the status. Which one is good is said by who reads it, and not to the library.
            $end = self::answered($status);

            if ($end['outcome'] === 'done') {
                $response->toArray(false);
            }

            $after = $response->getHeaders(false)['retry-after'][0] ?? null;

            if ($after !== null) {
                $end['retry_after'] = (int) $after;
            }
        } catch (DecodingExceptionInterface $failure) {
            $end = ['status' => $status, 'outcome' => UnknownOutcomeException::isCauseOf($failure) ? 'unknown' : 'failed', 'code' => 'answer_not_understood'];
        } catch (TransportExceptionInterface $failure) {
            $end = self::notAnswered($failure);
        }

        return $end + [
            'arrived' => $network->arrived,
            'credential_seen_by' => $network->credentialSeenBy,
            'happened' => $network->happened,
            'tries' => 1 + (int) ($response?->getInfo('retry_count') ?? 0),
            'spent_ms' => (int) round((CaseTime::$microseconds - $start) / 1000),
        ];
    }

    private function client(Network $network): HttpClientInterface
    {
        if ($this->client instanceof Closure) {
            return ($this->client)($network, $this->case['trusts'] ?? []);
        }

        ['hops' => $hops, 'waits_ms' => [$first, $second]] = $this->suite['rules'];
        $transport = new SingleDeliveryHttpClient(new MockHttpClient($network->answer(...), null));
        // One internal host for each client, as the option of the factory.
        $guard = new DefaultDestinationGuard($network->resolve(...), $this->case['trusts'][0] ?? null);
        $guarded = (new ReflectionMethod(HttpClientFactory::class, 'guard'))->invoke(null, $transport, $guard, ['no_proxy' => '*', 'max_redirects' => $hops]);
        // What a call to the factory with no number of repeats has.
        $tries = new ReflectionParameter([HttpClientFactory::class, 'create'], 'maxRetries');
        // The codes that the documentation of the factory gives, for a write with a key.
        $strategy = new GenericRetryStrategy([0, 423, 425, 429, 500, 502, 503, 504], $first, $second / $first, 0, 0.0);

        return (new ReflectionMethod(HttpClientFactory::class, 'retrying'))->invoke(null, $guarded, $strategy, $tries->getDefaultValue());
    }

    /**
     * The library answers with the status, and the names are the ones of the cases.
     *
     * @return array<string, mixed>
     */
    private static function answered(int $status): array
    {
        return ['status' => $status] + match (true) {
            $status === 200 => ['outcome' => 'done', 'code' => null],
            $status === 429 => ['outcome' => 'rejected', 'code' => 'rate_limited'],
            $status >= 500 => ['outcome' => 'failed', 'code' => 'system_unavailable'],
            $status >= 300 && $status < 400 => ['outcome' => 'failed', 'code' => 'too_many_redirects'],
            default => ['outcome' => 'rejected', 'code' => 'system_rejected'],
        };
    }

    /**
     * That nobody knows is said by the library, with a class. The other ends have
     * only a message.
     *
     * @return array<string, mixed>
     */
    private static function notAnswered(TransportExceptionInterface $failure): array
    {
        $text = $failure->getMessage();
        $outcome = UnknownOutcomeException::isCauseOf($failure) ? 'unknown' : 'failed';

        for ($cause = $failure; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof AnswerTooLargeException) {
                return ['outcome' => $outcome, 'code' => 'answer_too_large'];
            }
        }

        return match (true) {
            str_contains($text, 'Max duration') => ['outcome' => $outcome, 'code' => 'deadline_exceeded'],
            1 === preg_match('/^The answer (\d+) of .* a write does not go to another address/', $text, $told) => ['outcome' => $outcome, 'code' => 'redirect_not_followed', 'status' => (int) $told[1]],
            str_contains($text, 'has a user or a password inside') => ['outcome' => 'refused', 'code' => 'credential_in_address'],
            str_contains($text, 'only HTTPS is allowed'), str_contains($text, 'leaves HTTPS for HTTP') => ['outcome' => 'refused', 'code' => 'insecure_destination'],
            str_contains($text, 'is blocked for'), str_contains($text, 'blocked by Moodle') => ['outcome' => 'refused', 'code' => 'destination_refused'],
            str_contains($text, 'Failed to connect') => ['outcome' => $outcome, 'code' => 'connection_failed'],
            str_contains($text, 'closed with no answer') => ['outcome' => $outcome, 'code' => 'answer_lost'],
            default => ['outcome' => null, 'code' => $text],
        };
    }
}
