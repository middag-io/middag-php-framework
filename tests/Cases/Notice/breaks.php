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
];
