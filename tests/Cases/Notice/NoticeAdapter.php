<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Notice;

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\RateLimitPolicy;
use Middag\Framework\Security\Enum\SignatureEncoding;
use Middag\Framework\Security\HmacSignatureVerifier;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Notice\App\src\CaseClock;
use Middag\Framework\Tests\Cases\Notice\App\src\ReceiveController;
use Middag\Framework\Tests\Cases\RunningApplication;
use Symfony\Component\HttpFoundation\Request;

/**
 * Receives in a route of a standalone application, and signs with the same
 * verifier. The id, the time and the body are joined as Standard Webhooks says:
 * the library asks who calls for that text.
 */
final readonly class NoticeAdapter
{
    /** Calls in a minute. */
    private const int LIMIT = 5;

    /** The setting of a sender with no secret is there, and is empty. */
    private const string EMPTY = '';

    private HmacSignatureVerifier $signer;

    private RunningApplication $application;

    /** @param array<string, mixed> $suite */
    public function __construct(private array $suite, string $folder)
    {
        CaseClock::$now = CaseClock::START;
        ReceiveController::$secrets = array_map(fn (array $names): array => array_map(fn (string $name): string => $this->secret($name), $names ?: [self::EMPTY]), $suite['receiving']['sources']);
        $this->signer = new HmacSignatureVerifier(encoding: SignatureEncoding::Base64);
        $this->application = Applications::start(
            projectDir: $folder,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            rateLimit: new RateLimitPolicy(self::LIMIT),
        );
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function receive(array $step): array
    {
        $answer = $this->arrive($step);

        // With another time in the header, a receiver that signs without the time is refused as well.
        return isset($step['says_at']) && $answer['effect'] === 'none' ? $this->arrive($step, forgetsTheTime: true) : $answer;
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function sign(array $step): array
    {
        return ['signature' => 'v1,' . $this->signature(substr($step['secret'], strlen('whsec_')), $step['id'], $step['signed_at'], $step['body'])];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array{status: int, effect: string, value: ?string}
     */
    private function arrive(array $step, bool $forgetsTheTime = false): array
    {
        ReceiveController::$forgetsTheTime = $forgetsTheTime;
        CaseClock::$now = CaseClock::START + $step['at'];
        $body = (string) json_encode(array_intersect_key($step, ['id' => 1, 'type' => 1, 'version' => 1, 'value' => 1]));
        $body = ($step['malformed'] ?? false) ? '{half' : $body;
        $body = str_pad($body, $step['bytes'] ?? 0);
        $time = CaseClock::START + $step['signed_at'];
        $signatures = array_map(fn (string $name): string => 'v1,' . $this->signature($this->secret($name), $step['id'], $forgetsTheTime ? null : $time, $body), (array) $step['secret']);

        if ($step['tampered'] ?? false) {
            $body = str_replace('paid', 'free', $body);
        }

        $call = fn (string $content): int => $this->application->handle(Request::create("http://localhost/notices/{$step['source']}", 'POST', server: array_filter([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_WEBHOOK_ID' => $step['id'],
            'HTTP_WEBHOOK_TIMESTAMP' => (string) (isset($step['says_at']) ? CaseClock::START + $step['says_at'] : $time),
            'HTTP_WEBHOOK_SIGNATURE' => implode(' ', $signatures),
        ]), content: $content))->getStatusCode();

        for ($before = 0; ($step['over_limit'] ?? false) && $before < self::LIMIT; ++$before) {
            $call('{}');
        }

        ReceiveController::$effect = null;
        $status = $call($body);

        return ['status' => $status, 'effect' => ReceiveController::$effect === null ? 'none' : 'applied', 'value' => ReceiveController::$effect];
    }

    private function signature(string $secret, string $id, ?int $time, string $body): string
    {
        return $this->signer->computeSignature((string) base64_decode($secret, true), $time === null ? "{$id}.{$body}" : "{$id}.{$time}.{$body}");
    }

    private function secret(string $name): string
    {
        return $this->suite['receiving']['secrets'][$name] ?? '';
    }
}
