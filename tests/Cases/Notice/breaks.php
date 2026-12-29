<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$verifier = 'src/Security/HmacSignatureVerifier.php';

return [
    'an old signature holds' => [
        [$verifier, 'return abs($now - $timestamp) <= $toleranceSeconds;', 'return true;'],
    ],
    'the signature is not compared' => [
        [$verifier, 'return hash_equals($this->computeSignature($secret, $payload), $expectedSignature);', 'return true;'],
    ],
    'a sender with an empty secret is accepted' => [
        [$verifier, "if ('' === \$secret) {", 'if (false) {'],
    ],
    'a receiver may sign without the time' => [
        'by' => ['r09'],
        [$verifier, 'if ($buildPayload($other, $body) === $payload) {', 'if (false) {'],
    ],
    'a clock that is behind is not looked at' => [
        'by' => ['r08'],
        [$verifier, 'return abs($now - $timestamp) <= $toleranceSeconds;', 'return $now - $timestamp <= $toleranceSeconds;'],
    ],
    'a body that is not JSON is read as an empty one' => [
        'by' => ['r18'],
        ['src/Http/Request/RequestPayload.php', 'return $request->getPayload()->all() + $request->query->all();', "return (json_decode(\$request->getContent(), true) ?? ['value' => '']) + \$request->query->all();"],
    ],
    'nobody is stopped' => [
        'by' => ['r19'],
        ['src/Http/EventListener/RateLimitListener.php', 'if ($limit->isAccepted()) {', 'if (true) {'],
    ],
];
