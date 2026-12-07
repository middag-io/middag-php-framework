<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Security\Contract;

use SensitiveParameter;

/**
 * Verifies an inbound webhook signature and its freshness.
 *
 * The generic primitive behind HubSpot/Stripe/Jira webhook validation: the
 * caller assembles the provider's signed payload (for Stripe that is
 * `"{timestamp}.{body}"`, for HubSpot v3 `method + uri + body + timestamp`),
 * hands it here with the shared secret and the signature the provider sent, and
 * gets a constant-time yes/no plus a replay-guarding freshness check. It never
 * reads a request object, so it carries no host dependency.
 *
 * @api
 */
interface SignatureVerifierInterface
{
    /**
     * Compute the encoded HMAC of $payload under $secret. Exposed so callers
     * can build provider-specific comparisons; prefer {@see verify()} for the
     * actual check (it compares in constant time).
     */
    public function computeSignature(#[SensitiveParameter] string $secret, string $payload): string;

    /**
     * Constant-time check that $expectedSignature matches the HMAC of $payload
     * under $secret. Uses `hash_equals`, so it does not leak timing about where
     * a mismatch occurred.
     */
    public function verify(#[SensitiveParameter] string $secret, string $payload, string $expectedSignature): bool;

    /**
     * Is a signed request fresh enough to accept? True when $timestamp (a Unix
     * time in seconds) is within $toleranceSeconds of now in either direction —
     * rejecting both stale replays and implausibly future-dated requests.
     */
    public function isFresh(int $timestamp, int $toleranceSeconds): bool;

    /**
     * Verify a signature and its freshness as one call, with the timestamp
     * bound to the signed material.
     *
     * `$buildPayload` receives `$timestamp` and `$body` and returns the exact
     * string the provider signed (Stripe: `fn (int $t, string $b) => "$t.$b"`,
     * Slack: `fn ($t, $b) => "v0:$t:$b"`, both timestamps in seconds). The
     * signature is checked in constant time over that payload, then the
     * timestamp that went into the payload is tested with {@see isFresh()}. A
     * replayer who changes only the header timestamp therefore breaks the
     * signature.
     *
     * Binding check: `$buildPayload` is called a second time with a different
     * timestamp, and the two payloads must differ. A builder that ignores the
     * timestamp (or a payload whose digits match it only by chance) returns
     * false, so the timestamp is provably part of the signed material. It never
     * throws on attacker-controlled input (a builder that throws is the
     * caller's own bug and propagates).
     *
     * Replay limit: a request replayed inside `$toleranceSeconds` verifies
     * again, because nothing here remembers what it has seen. For exactly-once
     * handling keep a unique key on the provider's event id in the component's
     * own database; a cache entry is best effort, not a lock.
     *
     * Providers that send no timestamp (GitHub `X-Hub-Signature-256`, Jira) must
     * use {@see verify()}; their only replay protection is idempotency on the
     * event id. A provider that signs its timestamp in a unit other than
     * seconds has no documented builder, since {@see isFresh()} compares seconds.
     *
     * @param callable(int $timestamp, string $body): string $buildPayload builds the exact string the provider signed
     */
    public function verifyFresh(
        #[SensitiveParameter]
        string $secret,
        string $body,
        string $expectedSignature,
        int $timestamp,
        int $toleranceSeconds,
        callable $buildPayload,
    ): bool;
}
