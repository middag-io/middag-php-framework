<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$http = 'src/Http';

return [
    'the origin is enough, and an address that begins as ours is ours' => [
        ["{$http}/Security/RequestOriginChecker.php", "return str_starts_with(strtolower(\$request->headers->get(\$header) . '/'), \$target);", "return str_starts_with(strtolower(\$request->headers->get(\$header)), rtrim(\$target, '/'));"],
        ["{$http}/Security/AbstractCsrfTokenVerifier.php", 'final public function isRequestValid(Request $request, string $tokenId): bool
    {', 'final public function isRequestValid(Request $request, string $tokenId): bool
    {
        if (RequestOriginChecker::check($request) === true) { return true; }'],
    ],
    'the session never ends' => [
        ["{$http}/Auth/SessionAuthenticator.php", '$this->now() - $loggedInAt >= $this->lifetime', 'false'],
    ],
    'the sessions of a person do not end' => [
        ["{$http}/Auth/SessionAuthenticator.php", 'if ($this->generationOf($this->generations, $id) === $this->generationIn($record)) {', 'if (true) {'],
    ],
    'the sign-in keeps the session of before' => [
        ["{$http}/Auth/SessionAuthenticator.php", '$this->session->migrate(true);', 'true;'],
    ],
    'an address that says nothing is open' => [
        ["{$http}/Security/AccessGate.php", '|| (AccessSource::Undeclared === $requirements->source && AccessDefault::RequireLogin === $this->default)', ''],
    ],
    'the origin of a write is not looked at' => [
        'by' => ['s06', 's07', 's08'],
        ["{$http}/Security/AbstractCsrfTokenVerifier.php", 'if (false === RequestOriginChecker::check($request)) {', 'if (false) {'],
    ],
    'the token of a write is not looked at' => [
        'by' => ['s06'],
        ["{$http}/Security/AbstractCsrfTokenVerifier.php", 'if ($this->isTokenValid($request, $tokenId, $candidate)) {
                return true;
            }
        }

        return false;', 'if ($this->isTokenValid($request, $tokenId, $candidate)) {
                return true;
            }
        }

        return true;'],
    ],
    'an answer made with the session is left as the application wrote it' => [
        'by' => ['s11'],
        ["{$http}/Session/SessionCacheControlListener.php", 'if ($optedOut) {', 'if (true) {'],
    ],
    'any key opens an address of a session' => [
        'by' => ['a10'],
        ["{$http}/Security/AccessGate.php", 'private function authenticated(Request $request): bool
    {', "private function authenticated(Request \$request): bool
    {
        if (\$request->headers->has('Authorization')) { return true; }"],
    ],
];
