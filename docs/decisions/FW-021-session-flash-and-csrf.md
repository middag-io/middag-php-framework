---
title: 'Session, flash and CSRF on Symfony HttpFoundation and security-csrf'
status: accepted
date: 2026-12-04
last-updated: 2026-12-28
lang: en
domains: [framework, http, security]
deciders: [leadership]
decision: 'The session is the Symfony Session over a storage chosen per target, started by a listener that calls setSession(); flash is the Symfony FlashBag; CSRF is the symfony/security-csrf manager, built explicitly (own storage over the injected Session, per-request namespace), checked inside the access gate (the verifier port decides, the token is shared by a listener right after the gate), joined by an Origin / Sec-Fetch-Site check, part of the access gate and active whenever an authenticator or a session is bound, and open to hosts through one verification port; the XSRF-TOKEN cookie is the documented Inertia exception.'
related: [FW-001, FW-002, FW-003, FW-006, FW-010, FW-015, FW-016, FW-019, FW-020, FW-022, FW-024, FW-025]
enforced_by:
  mdgstan: []
  docs: []
---

# FW-021: Session, flash and CSRF on Symfony HttpFoundation and security-csrf

## Context

Every plugin on the framework needs a session for login state, one-shot messages and the CSRF token. The standalone runtime owns that session. A Moodle plugin runs inside a session the host opened and closes. A WordPress plugin has no PHP session, so its host supplies a session storage over its own persistence, and the same `Session` and `FlashBag` ride on top of it.

The framework carries its own version of three Symfony parts:

- **Session.** A session interface, a `$_SESSION` store, an array store and a start middleware. `$request->getSession()` throws, because nothing calls `setSession()` and nothing uses a `RequestStack`. A developer who knows Symfony expects `getSession()`, `getFlashBag()`, `invalidate()` and `migrate()`.
- **Flash.** A class named `FlashBag` whose `add()` replaces the message for a key. Symfony's `FlashBag::add()` appends. The class also holds a second bucket for validation errors, which has no Symfony counterpart.
- **CSRF.** A manager that keeps one fixed token per session, with no BREACH mask, no rotation, no token id and no namespace. It answers 419, which is Laravel's status. Its docblock says it exists to avoid `symfony/security-csrf`. It carries a security guarantee, so the maintenance cost of hand-written crypto-adjacent code outweighs one dependency.

Adopting the Symfony parts is not enough on its own. Five properties of the Symfony code fail outside the full-stack framework:

- **Cache headers.** `NativeSessionStorage` forces `cache_limiter` to `''` and `cache_expire` to `0`. That switches off PHP's own `nocache` headers. In a full-stack application `AbstractSessionListener` compensates by marking every response that used the session as private. Without a listener, a page that carries the session cookie, the `XSRF-TOKEN` cookie or the CSRF prop is cacheable by a proxy or a CDN.
- **Hardening is silent.** The storage applies its defaults with `ini_set()` without reading the current value. `setOptions()` returns without a word when headers are already sent or a session is active. `cookie_secure: auto` is skipped, not resolved. The options that are deprecated in 7.4 are ignored in 8.x.
- **Moodle session id.** `PhpBridgeSessionStorage` inherits `regenerate()`. Through `Session::invalidate()` and `Session::migrate()` it would change the session id behind the host's session manager, which stores that id. Its `start()` does not check that the host session is still open: after the host closes the session, writes to flash or attributes are lost without a sound.
- **Token storage defaults.** `CsrfTokenManager` with no arguments builds a `NativeSessionTokenStorage`, which calls `session_start()` on its own and ignores the hardened options. With no namespace it reads `$_SERVER['HTTPS']`, so behind a proxy that ends TLS the prefix is wrong and a valid token is refused. `SessionTokenStorage` and `SameOriginCsrfTokenManager` take the session and the namespace from whatever request is on the `RequestStack`, so the hardened session and the proxy-aware namespace would depend on a request that something pushed.
- **The mask is not rotation.** `getToken()` masks the output only. The stored value stays the same until `refreshToken()` or `clear()`. Rotation at login is work the framework has to do.

## Decision

### Session

- **Type.** Every signature uses `Symfony\Component\HttpFoundation\Session\SessionInterface`. Code that reads flash asks for `FlashBagAwareSessionInterface`. The framework has no session interface of its own: `Http\Contract\SessionInterface`, `NativeSession`, `ArraySession`, `StartSessionMiddleware` and a framework `FlashBag` do not exist, and no alias stands in for them.
- **One `Session` service.** The composition builds `new Session($storage, $attributeBag, $flashBag, null)`. It does not use `SessionFactory`, because that factory builds a lazy session from the request on the stack and the composition wants one `Session` over the hardened options it resolved. The same instance is injected into the session listener, the CSRF token storage, the authenticator and the flash listener.
- **Bag storage keys per plugin.** The bags take their storage key by constructor, as Symfony's `AttributeBag::__construct(string $storageKey)` and `FlashBag::__construct(string $storageKey)` do. The standalone composition keeps Symfony's default keys. On a host, where the plugins share the user's session, the adapter builds both bags with keys of the plugin, `_middag_<component>_attributes` and `_middag_<component>_flashes`, so the flash messages, the flashed validation errors and the intended URL of one plugin are never read or consumed by another (FW-016, session bags). The host's own token and notification queue stay site-wide.
- **`Middag\Framework\Http\Session\RequestSessionListener`.**
  - Subscribes to `kernel.request` at priority 128, the priority of Symfony's `AbstractSessionListener`.
  - On every request type it calls `$request->setSession($this->session)`, unless `$request->hasSession()` is already true (a host that set its own session wins). The `Session` belongs to the plugin, not to the process, so a sub-request of a guest plugin (FW-016, serving plugin) has its session too; the adapter's entry also attaches it before such a sub-request is handled.
  - The `Session` object is cheap: it opens the storage on first use, so the listener does not start a session.
- **`Middag\Framework\Http\Session\FlashShareListener`.** Subscribes to `kernel.request` at priority 120, main request only. It runs after the session listener (128) and before the router (32), and shares the flash messages (see Flash).
- **`Middag\Framework\Http\Session\SessionOptionsResolver`** computes the `NativeSessionStorage` constructor options and never loosens a value:

  ```php
  final class SessionOptionsResolver
  {
      /** @param array<string, false|string> $ini current session.* values, keys without the prefix */
      public function resolve(array $ini, bool $secure, bool $allowSameSiteNone = false): array;
      /** Directives that the storage does not accept on every supported line, with the value to force. */
      public function directivesOutsideStorage(array $ini): array;
      public static function currentIni(): array;
  }
  ```

  - `resolve()` returns only keys that `NativeSessionStorage` accepts on 7.4 and on 8.1:
    - `use_strict_mode=1`, `use_cookies=1`, `lazy_write=1`, `cookie_httponly=1`;
    - `cookie_samesite`: the stricter of the ini value and `Cookie::SAMESITE_LAX`, in the order `strict`, `lax`, `none`. An ini of `Strict` stays `Strict`; an empty ini or `None` gives `Lax`. `None` is kept only when the caller passes `$allowSameSiteNone` (an explicit composition option) and `$secure` is true;
    - `cookie_secure=1` when the ini is on or `$secure` is true; omitted otherwise (the storage skips `auto`);
    - `cache_limiter='0'` and `cache_expire=0`, always stated, never inherited from the constructor default.
  - `$secure` is `$request->isSecure()`, so it honours trusted proxies. It is not a read of `$_SERVER['HTTPS']`.
  - `cache_limiter='0'` is stated on purpose, and it is not the empty string. With `'0'`, PHP sends no cache headers (it is not one of its limiter names) and Symfony's `AbstractSessionHandler` sends none either, so the Cache-Control listener below owns the one `Cache-Control` header. With `''`, `AbstractSessionHandler` sends a `Cache-Control` of its own when the session starts. Keeping PHP's `nocache` would send a second `Cache-Control` and an `Expires` in the past next to the response's own. A real HTTP request proves the single header (`SymfonySessionIntegrationTest`).
  - `directivesOutsideStorage()` returns `use_only_cookies=1` when the ini has it off, and `use_trans_sid=0` when the ini has it on. `NativeSessionStorage` triggers a deprecation for both options on 7.4 and does not accept them on 8.x, so the factory applies them with `ini_set()` and never passes them to the storage. A session id never travels in a URL.
- **`Middag\Framework\Http\Session\SessionStorageFactory`** builds the storage for a target. It takes the target (`Standalone` or `Host`) and the environment, and the composition calls it when the `Session` service is first requested, so a console command that never touches the session builds no storage.
  - Standalone, `PHP_SESSION_NONE` and headers not sent: `new NativeSessionStorage($resolver->resolve(...))`.
  - **The server keeps the hash of the session id (amendment of 2026-12-28).** The standalone storage keeps each record under the SHA-256 of the id, with `HashedIdSessionHandler` (`@internal`) inside Symfony's `StrictSessionHandler`: who reads the store finds no value that opens a session. The class extends PHP's `SessionHandler`, so the handler that `session.save_handler` names (`files`, `redis`, `memcached` or another one of an extension) still keeps the record, with its `session.save_path`, its locks and its sweep, and no application says which one to wrap. The hash has no salt, because the id is random and long. A script outside the composition that opens the same session by the id does not find it, and neither does the upload progress of PHP, which writes before any handler of PHP code is set. The storage of a host is returned as it is, and is never wrapped.
  - Standalone with a session already active (`session.auto_start=1`): `LogicException`. The hardened options would be dropped without a message, so the factory fails loud.
  - Standalone on a web SAPI with headers already sent: `LogicException`, for the same reason.
  - Host: the adapter supplies a `HostSessionStorage`, and the factory returns it. The framework never builds a raw `PhpBridgeSessionStorage` itself, so `regenerate()` is never open on a host session by accident.
  - `MockArraySessionStorage` only when the environment is `test` or the composition passes the explicit option for it. A CLI SAPI that is neither throws a `LogicException` that names the option, so a long-running CLI worker never shares one `Session` between users. `PHP_SAPI === 'cli-server'` is a web SAPI and uses the native storage.
- **`Middag\Framework\Http\Session\SaveSessionListener`** (standalone composition only).
  - `kernel.response`, priority -1001, main request: if the session is started, call `$session->save()`.
  - It runs after every other response listener, as Symfony's does, so a redirect never races the next request on a handler without locking.
  - Host kernels do not register it: the host owns the write and the close. An adapter whose storage persists on `save()` registers its own listener, which saves on every request type, or once at the host's shutdown, because on a host a plugin can run only as a sub-request (FW-016) and what a sub-request wrote must persist too.
- **Cache-Control.** `Middag\Framework\Http\Session\SessionCacheControlListener`:
  - `kernel.response`, priority -1000, main request only, registered on every target (standalone, Moodle and WordPress).
  - Reads `AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER`, always removes it from the response, and does nothing when it was set.
  - Acts when the session was used or when the request carries the attribute `_middag_csrf_token`. The session counts as used when the request has one (`hasSession(true)`) and `$session->getUsageIndex() > 0` for a `Session`, `$session->isStarted()` otherwise. The token attribute covers the hosts whose token does not come from the `Session` (the Moodle sesskey, the WordPress nonce), so a response that embeds a token is never cacheable. It does nothing when neither holds.
  - Otherwise it sets `private`, `max-age=0` and `must-revalidate`, and an `Expires` of now. `max-age` is always 0, also when the response carried a longer one.
  - A route that wants a cacheable response with session data sets the opt-out header and owns the consequences.
- **Flash.**
  - Messages use `$session->getFlashBag()`, the Symfony `FlashBag`: `add()` appends, `all()` and `get()` read and clear.
  - `FlashMessages::fromArray()` of the UI package takes `FlashBag::all()` as it is (a list of strings per level, with the four known level keys).
  - `AutoExpireFlashBag` is the documented Symfony choice for messages that must live exactly one request whether read or not. The composition option `flashBag` accepts it. The default stays `FlashBag`, which keeps a message until it is read.
  - `AbstractController::flash()` (FW-022) writes to `RequestStack::getCurrentRequest()->getSession()->getFlashBag()`. That session is the one `RequestSessionListener` attached with `setSession()`, so it is the same `FlashBag` that `FlashShareListener` reads.
  - The sharing step gives the `flash` prop as a closure, and the Inertia page calls it after every other prop. An answer without the prop (a redirect, an error, a partial reload that does not ask for it) leaves the messages in the bag for the next page, and so does a page that fails while it is made. A page that is asked for ahead (`Purpose: prefetch`, `Sec-Purpose`) or by HEAD has an empty `flash` and leaves them too: maybe nobody sees it.
  - The sharing step reads the flash only when `$request->hasPreviousSession()` is true. An anonymous request never starts a session to look for messages.
  - Validation errors do not go in the flash bag. They are the Inertia layer's own concern: `Middag\Framework\Http\Session\FlashedErrors` stores the serialized envelope (`bag` and `errors`) in one session attribute and reads and deletes it on the next request. It has one writer and one reader, so a bag name never outlives its errors. Unlike the messages, the errors do not wait for a page that shows them: the next request reads and deletes them, whatever it answers. They belong to the form that was just sent, and errors that waited longer could show in another form. There are two exceptions, and in both the page that the person sees comes later. The 409 of a new version leaves the errors, because the browser loads that same page again. A page that is asked for ahead, or by HEAD, has empty `errors` and leaves them, because the client keeps that page and could show them in another form.
- **`Middag\Framework\Http\Session\HostSession` and `HostSessionStorage`** are the contract for hosts whose session or session store is owned by the host. Both live in the framework so the conformance kit (FW-024) can test them.
  - `HostSessionStorage` is an interface that extends `SessionStorageInterface`. It holds no PHP-session code, so a host picks the base that fits its store: Moodle extends `PhpBridgeSessionStorage`, and WordPress writes a storage over user meta or a transient.
    - `public function hostSessionActive(): bool`.
    - `public function supportsRegenerate(): bool` and `public function supportsSave(): bool`.
    - `start()` and `getBag()` throw `HostSessionInactiveException` (extends `MiddagException`, the root of every framework exception) when `hostSessionActive()` is false. After the host closes its session, a write fails loud and is never lost.
    - With `supportsRegenerate()` false, `regenerate()` throws `HostSessionOwnedException` (extends `MiddagException`): the id belongs to the host. With it true, `regenerate()` changes the id and keeps the data.
    - With `supportsSave()` false, `save()` does nothing and the host closes the session. With it true, `save()` persists the bags to the host store.
  - `HostSession extends Session`. When `supportsRegenerate()` is false, its `invalidate()` and `migrate()` throw `HostSessionOwnedException` before they touch the storage. `Session::invalidate()` clears the storage first and fails later in `regenerate()`, which would leave a wiped session behind a failed call.
  - `invalidate()` and `migrate()` run exactly as in Symfony on the standalone `Session`, and on a `HostSession` whose storage answers `supportsRegenerate()` true.
- **Session bag keys are options.** The keys under which the session stores its data are options of `HttpKernelFactory::registerSession()`, so a host passes the keys of its plugin and no class changes: `attributes_key` (the attribute bag, default Symfony's `_sf2_attributes`), `flash_key` (the flash bag, default Symfony's `_symfony_flashes`), `errors_key` (the flashed validation errors, default `_middag_errors`) and `csrf_namespace` (the CSRF token storage, default `_csrf`). The standalone values are the defaults, and the three are parameters (`middag.session.flash_key`, `middag.session.errors_key`, `middag.session.csrf_namespace`) that the flash, errors and CSRF services read. An empty value is refused. The other options are `flash_bag`, `environment`, `mock_storage`, `allow_same_site_none` and `host_storage`.
- **Limit.** The native storage is the PHP request model: one request per process (FPM, CGI, built-in server). A long-running worker builds the kernel per request or does not use the native storage. The framework does not reset the `Session` service between requests.

### CSRF

- **Manager.** `Symfony\Component\Security\Csrf\CsrfTokenManager` is the engine. It is never built with constructor defaults. Every argument is passed:

  ```php
  new CsrfTokenManager(
      new UriSafeTokenGenerator(256),
      $this->storage,                                   // SessionCsrfTokenStorage
      static fn (): string => $request->isSecure() ? 'https-' : '',
  );
  ```

- **`Middag\Framework\Http\Security\SessionCsrfTokenStorage implements ClearableTokenStorageInterface`.**
  - Constructed with the injected `SessionInterface` and the namespace (an option of `registerSession()`, default `_csrf`). It needs no `RequestStack`.
  - It stores `$session->set('_csrf/' . $tokenId, $token)`, the layout of Symfony's `SessionTokenStorage`.
  - It reads and writes through `Session`, so the first token opens the session with the hardened storage options. Symfony's `NativeSessionTokenStorage` is never used.
  - `clear()` removes every key under `_csrf/`.
- **`Middag\Framework\Http\Security\CsrfTokenVerifierFactory`** builds the manager for one request, because the namespace callable takes the request explicitly and must not depend on a request pushed on the stack. `isSecure()` reads `X-Forwarded-Proto` only through `Request::setTrustedProxies()`, which the composition calls before it creates the request (FW-025). A token made on HTTP is not valid on HTTPS, as in Symfony.
- **The port.** `Middag\Framework\Http\Security\CsrfTokenVerifierInterface` is what the access gate calls (FW-020, step 3 of `AccessGate::decide()`):

  ```php
  interface CsrfTokenVerifierInterface
  {
      /** The value the client echoes back. For the standalone verifier it is the masked token. */
      public function getToken(Request $request, string $tokenId): string;

      /** Gate call. True for safe methods; otherwise the stateless hook (no host cookie session), origin check, candidate, token. */
      public function isRequestValid(Request $request, string $tokenId): bool;
  }
  ```

  - `Middag\Framework\Http\Security\AbstractCsrfTokenVerifier implements CsrfTokenVerifierInterface` owns `isRequestValid()` once, for every target:
    1. The request is safe only when `$request->isMethodSafe()` is true (GET, HEAD, OPTIONS, TRACE, QUERY) **and** `$request->getRealMethod()` is also one of those. A method override never turns an unsafe request into a safe one: a POST that carries `_method=OPTIONS` is checked. Safe gives `true`.
    2. Only when the wiring gave the verifier a `HostSessionStorage` and it says no host session is open, and the request carries no ambient credential (an `Authorization` header with any scheme but `Bearer`: Basic, Digest, Negotiate, NTLM, in any case; a server variable a server fills in after authenticating the request, sometimes after taking the header away: `PHP_AUTH_USER`, `PHP_AUTH_DIGEST`, `AUTH_TYPE`, `REMOTE_USER` and their `REDIRECT_` copies, which Apache leaves after an internal rewrite to the front controller; or a verified TLS client certificate, `SSL_CLIENT_VERIFY` equal to `SUCCESS`; each read from the request's server bag, `$_SERVER` and `$_ENV`): `protected function statelessRequestIsValid(Request $request, string $tokenId): ?bool`. `true` accepts the request without the origin check, `false` refuses it, `null` goes on to step 3. A request that rides the host's cookie session never reaches the hook, even when it also carries an explicit token: steps 3 to 5 decide. The hook returns `true` only for a credential the browser never attaches on its own, such as an `Authorization: Bearer` header or a token in the body (amendment of 2026-12-28: a key in the address is no longer named here as one, because the address stays in the history, in the logs and in the `Referer`; the order of the checks does not change); never for a cookie, and never for HTTP Basic, which the browser keeps and sends again by itself. This is Symfony's model: a stateless firewall authenticated by a token passes neither the CSRF check nor the origin check, because its credential is not ambient. A request with an ambient credential always passes the origin check first, whatever the hook answers: the hook is consulted after step 3 for it, so a hook that wrongly answers `true` for Basic or a single sign-on scheme never opens a cross-origin request. A single sign-on identity that a proxy injects as a request header (`X-Forwarded-User`, `X-Remote-User` and the like) is not detected: a host behind such a proxy refuses those requests in its hook. The hook is safe only under two conditions the host keeps: its `HostSessionStorage::hostSessionActive()` is `true` whenever a cookie would authenticate the request, and `true` from the hook means the request is authenticated by the very credential the hook validated and by nothing else. A REST endpoint that accepts the attacker's own valid Bearer token and then acts as the user of the victim's cookies breaks the second condition. The CSRF verifier kit checks both conditions and the ambient credential rule on a host's real hook. A verifier that overrides the hook must return a request it accepts from `statelessRequest()` and a request with a valid credential of another user from `statelessRequestOfAnotherUser()`, or the kit fails; `withCookieSession()` sets the host's real session cookie and boots the host session from it, never a flag of the storage. The kit then expects the refusal of another user's credential on a request that rides the victim's cookie session. A host may tie the stateless verdict to the request instance it authenticated, so a case that expects the hook to accept always takes a fresh request from `statelessRequest()`, never a clone. A host that keeps the session per entry, whose stateless entry never reads the session cookie (Moodle's web-service entry, `NO_MOODLE_COOKIES`), cannot open the session on a request the hook accepted; it returns true from `hostSessionIsPerEntry()`. The two cookie cases then prove, with the host's real storage and never a fixture flag, that the cookie opens no session on the stateless entry and that the verdict for another user's credential is the same with the cookie and without it. The guarantee is the same in both modes: a request the hook accepts never acts as the cookie's user.
    3. The same-origin check below. A `false` is a refusal.
    4. `protected function candidates(Request $request): list<string>` returns the values the client sent. The default returns, in order and without empty values, header `X-CSRF-Token`, header `X-XSRF-TOKEN` and `_token` from `$request->getPayload()` (form body or JSON body). A host extends it with its own sources.
    5. `abstract protected function isTokenValid(Request $request, string $tokenId, string $value): bool`. The request is valid when any candidate validates, so the `X-XSRF-TOKEN` that an axios client sends on its own (the token of id `middag`) does not hide a correct `_token` for `#[Csrf(id: ...)]`. No candidate, or none that validates, is a refusal.
  - `SymfonyCsrfTokenVerifier` (standalone) extends it and wraps the manager built above.
  - Moodle extends it with its `sesskey` check and adds the `sesskey` value to `candidates()`. WordPress extends it with a nonce check, adds `_wpnonce` and `X-WP-Nonce` to `candidates()`, and uses the token id as the nonce action, so it honours the id. A host verifier that has one value per session (the Moodle sesskey) ignores `$tokenId` and declares it with `honoursTokenId()` false in the kit (FW-024).
  - The gate and the verifier are FW-020's. CSRF is part of the access gate and is active whenever an authenticator or a session is bound, through `AccessGate::csrfApplies()` (FW-020), the one place that holds the condition. In the standalone composition CSRF protection is on whenever there is a session, with or without a login or an authenticator: an unsafe method (POST, PUT, PATCH, DELETE) on a request that has a session must carry a valid token, or the request gets 403 with the code `csrf_token_mismatch`. A composition with `NoAuthenticator::None` therefore binds the verifier, registers `CsrfTokenShareListener` and `XsrfCookieListener`, and shares the `csrfToken` prop like one with an authenticator. A composition with an authenticator or a session and no verifier fails the boot there. Moodle and WordPress keep their host rules: the sesskey and the nonce verifiers behind their authenticators.
- **Mask.** The value handed to the client is `getToken()->getValue()`. It is masked afresh on every call (a different string each response). `isTokenValid()` unmasks it. The stored token does not change.
- **Rotation.** The authenticator rotates, like `SessionAuthenticationStrategy`:
  - `login()`: `$session->migrate(true)`, then `$csrfStorage->clear()`;
  - `logout()`: `$session->invalidate()`, then `$csrfStorage->clear()`.
  - The authenticator receives the `ClearableTokenStorageInterface` by constructor (FW-020). Hosts do not use this path: the host rotates its own session and token.
  - Login and logout answer with a 303 redirect, so the next page reads a fresh token; a component that renders in place instead keeps the `csrfToken` prop it was given before the rotation, which fails closed (403 `csrf_token_mismatch`), while the `XSRF-TOKEN` cookie is already the new one.
- **Where the check runs.** In `AccessGate::decide()` (FW-020), after login and capability, so an anonymous request gets the login answer, not a CSRF answer. The gate reads `csrfExempt` and `csrfTokenId` from `AccessRequirements`, which `AccessRequirementReader` fills from `#[Csrf]` (class first, method last, the method wins). A refusal is `AccessOutcome::CsrfRejected`, thrown as the exception below. The order is asserted by FW-020's gate test.
- **`Middag\Framework\Http\Security\CsrfTokenShareListener`.**
  - `kernel.controller`, priority 118 (the gate is at 128, FW-020), main request only, so it runs after the gate accepted the request. It is registered whenever `AccessGate::csrfApplies()` is true, which is always the case in the standalone composition.
  - For every route that did not opt out, safe or not, public or not, it asks the verifier for the token of the route's id once, shares it as the Inertia prop `csrfToken`, and puts it in the request attribute `_middag_csrf_token`. Since 2026-12-28 there is one exception, in an application with no host: on a public page, a visitor with no session gets no token and no cookie, and the page opens no session (see Deliberate exceptions). The prop is then `null`, unless the action itself opened the session, and the first token goes with that response. A route that opted out never touches the session through CSRF.
  - It does not decide anything: a request that reaches it was already accepted.
  - A sub-request gets no `csrfToken` prop and no `_middag_csrf_token` attribute from it; a guest plugin (FW-016) that renders a form in another plugin's page takes the token from its verifier.
- **Failure.** `Middag\Framework\Exception\MiddagCsrfTokenMismatchException extends MiddagAuthorizationException`. It maps to 403, and its envelope code is `csrf_token_mismatch` (a row of the single code table, FW-010). The response is `error=csrf_token_mismatch` on every target. 419 is not used.
- **`XSRF-TOKEN` cookie (Inertia layer).** `Middag\Framework\Http\Inertia\XsrfCookieListener`:
  - `kernel.response`, priority -100, main request, only when the request attribute `_middag_csrf_token` exists;
  - writes `Cookie::create($name, $value, 0, $path, null, $request->isSecure(), false, false, $sameSite)` with `ResponseHeaderBag::setCookie()`, where `$name` is `XSRF-TOKEN` unless the composition passes another one (`middag.session.xsrf_cookie_name`; in the standalone composition `SessionCookieOptions::$xsrfCookieName`, FW-025, Cookies);
  - `Secure` follows `isSecure()` (trusted proxies apply), `HttpOnly` is off so the JS client can read it, `SameSite` and `Path` come from the same cookie options as the session cookie (default `lax` and `/`), and the value is URL-encoded by `Cookie`;
  - the cookie carries the same masked value as the prop, and it runs before the Cache-Control listener, so a response with the cookie is private.
- **Opt-out and token id.** `Middag\Framework\Http\Attribute\Csrf` (class, method and function, not repeatable). `TARGET_FUNCTION` lets a closure carry its own declaration:

  ```php
  #[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
  final readonly class Csrf
  {
      public function __construct(
          public ?string $id = null,   // null: the component's default id
          public bool $disabled = false,
      ) {}
  }
  ```

  - `#[Csrf(disabled: true)]` is the opt-out for a route (`csrfExempt` in `AccessRequirements`) (a webhook, a bearer-token API). It follows the path rule of `#[Auth(login: false)]` (FW-020): it counts only in the body of the concrete controller class (on the class, or on a method that class itself declares) or on the closure itself. An opt-out on an ancestor, in a trait or on an inherited method is ignored, so descendants keep their check. `middag:routes:access` shows the state in its `csrf` column and `--strict` lists the exempt routes.
  - `#[Csrf(id: 'delete_user')]` makes the route check the token of that id. The client gets it from a prop the controller shares from the verifier, and sends it in `_token`.
  - Without an id, the route checks the component's default id (FW-015, Component state): the host component name from `HostComponentContextInterface`, which both adapters bind, or in the standalone composition the application id from the `name` of the project's `composer.json`, both normalized to `[a-z0-9_]`. Two plugins on one site therefore never accept each other's default token (on WordPress, each plugin's nonce action is its own). `AccessRequirementReader` resolves the id once, when it is built; `Csrf::DEFAULT_ID` (`middag`) is used only by a container that knows no component, and the first such container of a process logs a warning through PHP's error log. Uniqueness comes from the host, with one limit. A Moodle frankenstyle name already holds only `[a-z0-9_]`, so two Moodle components never share an id. WordPress slugs may differ only in `-` and `_` (`acme-shop`, `acme_shop`): both plugins can be installed on one site, and they then share the default token id and the default cache namespace. A plugin that may meet such a neighbour sets `#[Csrf(id: ...)]` on its routes and its own cache namespace.
  - On hosts, the id does not change the check when the host verifier has one value.
- **Same-origin check.** `Middag\Framework\Http\Security\RequestOriginChecker::check(Request): ?bool` follows the private `isValidOrigin()` of `SameOriginCsrfTokenManager`:
  - `Sec-Fetch-Site` present: `true` only for `same-origin`; anything else (`same-site`, `cross-site`, `none`) is `false`;
  - otherwise the target is `getSchemeAndHttpHost() . '/'`; `Origin` then `Referer` are compared with `str_starts_with($source . '/', $target)`; a match is `true`;
  - a header that is present and does not match is `false`; a present `Origin` decides alone, as in `SameOriginCsrfTokenManager`: a matching `Referer` never rescues a mismatching `Origin`, and `Referer` is read only when there is no `Origin`;
  - no header at all is `null`.
  - `AbstractCsrfTokenVerifier` rejects on `false`. On `true` or `null` it still requires a valid token. Origin alone never replaces the token.
  - `Origin: null` (the literal string) is `false`. Symfony treats it as missing.
  - `getSchemeAndHttpHost()` depends on trusted proxies and trusted hosts, set by the composition (FW-025).
- **Dependency.** `symfony/security-csrf` and `symfony/security-core` enter `require`, both `^7.4 || ^8.1`.
  - The standalone default composition carries the CSRF guarantee, and that composition is part of the public API (FW-025). A `suggest` entry would leave the default without its guarantee.
  - The same constraint on both packages stops Composer from mixing lines.
  - Weight, written here and accepted: 11 PHP files (72 KB) in `security-csrf` on 7.4 (12 files, 76 KB on 8.1, which adds `SameOriginCsrfListener`), 105 files (about 945 KB) in `security-core`, and 18 files (about 110 KB) in `password-hasher`, which `security-core` pulls in. Moodle and WordPress plugins carry all three in `vendor/` and never call the manager. The cost is accepted so the family has one dependency set and the host verifier is a port, not a second code path.
  - Symfony 8.x needs PHP 8.4.1 for `security-csrf`, `security-core`, `http-foundation` and `http-kernel`. On PHP 8.3, the framework's floor, Composer resolves 7.4. On PHP 8.4 and later it can resolve 8.1. Both are inside the supported range.

### Where 7.4 and 8.1 differ

| Point | 7.4 | 8.1 | Effect on this decision |
|---|---|---|---|
| `use_only_cookies` and other options | accepted, deprecation triggered | not a valid option, ignored | the resolver never passes them; the factory uses `ini_set()` |
| `SameOriginCsrfTokenManager` response hooks | live methods | deprecated, moved to `SameOriginCsrfListener` | the framework copies only the origin logic, so it does not depend on either shape |
| `IsCsrfTokenValid` listener | `kernel.controller_arguments`, 25 | also `ControllerAttributeEvent` | not used: the framework has its own attribute, checked in the access gate (FW-020) |
| Method override and `isMethodSafe()` | a POST overridden to `GET`, `HEAD`, `CONNECT` or `TRACE` is accepted with a deprecation (`Request.php:1291-1293`); `OPTIONS` and `QUERY` overrides are accepted | the override to `GET`, `HEAD`, `CONNECT` or `TRACE` is ignored (`Request.php:1291-1293`); `OPTIONS` and `QUERY` overrides are accepted | a request is safe only when `getRealMethod()` is safe as well |
| `use_trans_sid` | accepted by `NativeSessionStorage`, deprecation triggered | not a valid option | the resolver never passes it; the factory forces `0` with `ini_set()` |
| `ControllerEvent::getAttributes()` | list per class | flat list, accepts `'*'` | `getAttributes(Csrf::class)` returns a list on both |
| Minimum PHP of the security and HttpFoundation packages | 8.2 | 8.4.1 | PHP 8.3 resolves 7.4 |

## Symfony/Laravel reference

Symfony 7.4: `symfony/*` v7.4.25. Symfony 8.1: `symfony/http-foundation`, `symfony/http-kernel` and `symfony/security-core` v8.1.13; `symfony/security-csrf` v8.1.0 (the latest tag of that package in the checked tree). Laravel: `laravel/framework` v13.45.0, paths under `src/Illuminate`.

| Behaviour | Reference (7.4 / 8.1) |
|---|---|
| `NativeSessionStorage` constructor defaults (`cache_limiter=''`, `cache_expire=0`, `use_cookies`, `lazy_write`, `use_strict_mode`) | HttpFoundation `Session/Storage/NativeSessionStorage.php` 7.4 `:78-100`, defaults `:84-90`; 8.1 `:71-93`, defaults `:77-83` |
| `setOptions()`: returns when headers sent or session active; `ini_set()` with no read of the current value; `cookie_secure: auto` skipped | same file, 7.4 `:321-349` (guard `:323`, `auto` `:343`, `ini_set` `:346`); 8.1 `:308-330` (guard `:310`, `auto` `:324`, `ini_set` `:327`) |
| Deprecated options in 7.4, ignored in 8.x (`use_only_cookies`, `use_trans_sid`) | same file, 7.4 valid list `:327-335` (`use_only_cookies`, `use_trans_sid` at `:333`), deprecation `:338-339`, defaults documented `:71-72`; 8.1 valid list `:313-320`, no deprecated keys |
| `regenerate()` calls `session_regenerate_id()` | same file, 7.4 `:213`; 8.1 `:200` |
| `save()` closes the PHP session | same file, 7.4 `:216-253`; 8.1 `:203-240` |
| `getBag()` starts or loads the session | same file, 7.4 `:278-291`; 8.1 `:265-278` |
| Bridge storage: `start()` only loads, `clear()` clears bags only | HttpFoundation `Session/Storage/PhpBridgeSessionStorage.php` 7.4 and 8.1 `:33-42`, `:44-54` |
| Storage factories, and the session factory that needs a `RequestStack` | `Session/Storage/NativeSessionStorageFactory.php` 7.4 and 8.1 `:23-36`; `Session/SessionFactory.php` 7.4 and 8.1 `:27-37` |
| `Session`: constructor, `getUsageIndex()`, `invalidate()` (clear, then migrate), `migrate()` (regenerate), `getFlashBag()` | `Session/Session.php` 7.4 and 8.1 `:43`, `:120`, `:145-150`, `:152-155`, `:209` |
| `Request` session API and cookie-based "previous session" | `Request.php` 7.4 and 8.1 `hasPreviousSession()` `:817`, `hasSession()` `:832`, `setSession()` `:837`, `setSessionFactory()` `:847` |
| `isSecure()`, `getSchemeAndHttpHost()`, trusted proxies and hosts | `Request.php` 7.4 and 8.1 `isSecure()` `:1178`, `getSchemeAndHttpHost()` `:1075`; `setTrustedProxies()` 7.4 `:619`, 8.1 `:649`; `setTrustedHosts()` 7.4 `:666`, 8.1 `:696` |
| `isMethodSafe()` (the list includes `QUERY`), `getRealMethod()`, method override, `getPayload()` | `Request.php` `isMethodSafe()` 7.4 `:1516` (list `:1518`), 8.1 `:1509` (list `:1511`); `getRealMethod()` `:1311` on both; override block `:1279-1293` on both; `getPayload()` 7.4 `:1611`, 8.1 `:1604` |
| `FlashBag::add()` appends; `all()` and `get()` clear | `Session/Flash/FlashBag.php` 7.4 and 8.1 `add()` `:47-49`, `get()` `:62-72`, `all()` `:75-80` |
| `AutoExpireFlashBag`: messages move from `new` to `display` and expire next request | `Session/Flash/AutoExpireFlashBag.php` 7.4 and 8.1 `:19`, `:42-50`, `:53-55` |
| `MockArraySessionStorage` | `Session/Storage/MockArraySessionStorage.php` 7.4 and 8.1 `:28`, `:53`, `:68` |
| Session listener: lazy session factory, priority 128; response save, cookie, usage-index test and Cache-Control; opt-out header; `@internal` handlers | HttpKernel `EventListener/AbstractSessionListener.php` 7.4 and 8.1 `:41` (header), `:46`, `:56` and `:99` (`@internal`), `:58-96`, `:101-227`, `:108-110`, `:142`, `:203-214`, `:270-276` |
| Cookie and response cookie API | HttpFoundation `Cookie.php` 7.4 and 8.1 `create()` `:120`, `SAMESITE_*` `:21-23`; `ResponseHeaderBag.php` `setCookie()` 7.4 and 8.1 `:162` |
| Kernel events and controller attributes | HttpKernel `KernelEvents.php` 7.4 and 8.1 `REQUEST` `:39`, `CONTROLLER` `:60`, `RESPONSE` `:92`; `Event/ControllerEvent.php` `getAttributes()` 7.4 `:88-107`, 8.1 `:99-132` |
| CSRF manager: explicit arguments, defaults `NativeSessionTokenStorage` and `$_SERVER['HTTPS']` | Security Csrf `CsrfTokenManager.php` 7.4 and 8.1 `:40-64` (generator `:42`, storage `:43`, namespace `:45-48`) |
| `getToken()` masks the output; `refreshToken()`; `isTokenValid()` unmasks; the stored value is fixed | same file `:66-78`, `:80-88`, `:95-103`, `randomize()` `:110-116`, `derandomize()` `:118-131` |
| Token storage contracts and the two shipped storages | `TokenStorage/TokenStorageInterface.php` `:28-46`; `ClearableTokenStorageInterface.php` `:22`; `NativeSessionTokenStorage.php` `:99-100` (`session_start()`); `SessionTokenStorage.php` `:36-41` (`RequestStack`), `:86-94`, `:99-101`, all identical on 7.4 and 8.1 |
| Token generator | `TokenGenerator/UriSafeTokenGenerator.php` 7.4 and 8.1 `:26-40` |
| Same-origin manager: `final`, needs a `RequestStack`, origin logic is private, token is replaced not added | `SameOriginCsrfTokenManager.php` 7.4 `:58`, `:70-77`, `:116-191`, `:236-257`; 8.1 `:58`, `:70-77`, `:116-191`, `:261-282` |
| Same-origin response hooks | 7.4 `:193-231` live; 8.1 `:193-229` deprecated, and `SameOriginCsrfListener.php` `:19-71` |
| `Sec-Fetch-Site` support starts in 7.4 | Security Csrf `CHANGELOG.md` 7.4 `:4-7` (8.1 keeps the entry at `:10-13` and adds the listener at `:4-8`) |
| Rotation at login: `migrate(true)` then `clear()` | Security Http `Session/SessionAuthenticationStrategy.php` 7.4 and 8.1 `:47-55` |
| `#[IsCsrfTokenValid]` and its listener | Security Http `Attribute/IsCsrfTokenValid.php` 7.4 `:16-48`, 8.1 `:17-51`; `EventListener/IsCsrfTokenValidAttributeListener.php` 7.4 `:61-63` (priority 25), 8.1 `:36-47`, `:77-80` |
| `HttpExceptionInterface` status and headers drive the response status | HttpKernel `EventListener/ErrorListener.php` 7.4 and 8.1 `:48-66` |
| Minimum PHP and package requirements | `security-csrf/composer.json` 7.4 `:19-20`, 8.1 `:19-21`; `security-core/composer.json` 7.4 `:19`, `:23`, 8.1 `:19-21`; `http-foundation/composer.json` and `http-kernel/composer.json` `:19` (7.4 `>=8.2`, 8.1 `>=8.4.1`) |
| Laravel: same-origin or token, `except` list, 419 | `illuminate/foundation` `Http/Middleware/PreventRequestForgery.php` `handle()` `:95-112`, `hasValidOrigin()` `:143-160`, `except()` `:261`; `Foundation/Exceptions/Handler.php` `:779` |
| Laravel: token sources and the `XSRF-TOKEN` cookie | same middleware `getTokenFromRequest()` `:183-196`, `newCookie()` `:239-252` |
| Laravel: the session starts and the cookie is added on a read, for every route of the web group | `Foundation/Configuration/Middleware.php` `getMiddlewareGroups()` `:544-556`; `Session/Middleware/StartSession.php` `handle()` `:50-72`, `handleStatefulRequest()` `:109-125`, `addCookieToResponse()` `:221-229`; `PreventRequestForgery::handle()` `:95-108` (a read passes and still gets the cookie) |
| Laravel: session token and its regeneration | `illuminate/session` `Store.php` `token()` `:745`, `regenerateToken()` `:755` |

## Deliberate exceptions

- **The session listener also attaches the session on a sub-request.** Symfony's `AbstractSessionListener` skips a sub-request, because whoever creates one copies the session. On a host, a guest plugin's request is new and not a copy of the main one (FW-016, serving plugin), so `RequestSessionListener` attaches the plugin's `Session` on any request type, next to the adapter's entry, which also attaches it.
- **Own listeners, not `SessionListener`.** `AbstractSessionListener` marks its constructor and handlers `@internal`, builds the session from a container service `session_factory` that needs a `RequestStack`, and also writes the session cookie to the response for long-running runtimes. The framework wants none of that. It splits the work into three small listeners and keeps Symfony's priorities and its opt-out header.
- **The save step is its own listener and is standalone only.** Symfony saves inside the same response handler. On hosts the host owns the write, so the step is not registered there.
- **`max-age` is always 0 on a response that used the session.** Symfony keeps a private `max-age` that the response already had. The framework takes the stricter value, so no proxy can hold a response that carries session data, and leaves the opt-out header to anyone who needs more.
- **`cache_limiter` is stated, not kept from the ini.** It is `'0'`, not `''`: the empty string makes Symfony's session handler send its own `Cache-Control`, and keeping `nocache` would produce two. The listener is the single owner.
- **`use_only_cookies` and `use_trans_sid` go through `ini_set()`.** The storage options are deprecated on 7.4 and gone on 8.x.
- **`HostSession` and `HostSessionStorage` have no Symfony counterpart.** Symfony expects to own the session id. A host that owns it needs `regenerate()`, `invalidate()` and `migrate()` blocked, `start()` loud and `save()` empty. A host whose store lets the framework own the id or flush on `save()` says so through `supportsRegenerate()` and `supportsSave()`, and the kit asserts the behaviour that matches the answer. The storage is an interface, not a class that extends `PhpBridgeSessionStorage`, because a WordPress storage over user meta or a transient has no PHP session to bridge.
- **With no host, the form of a public page is protected by the origin alone (2026-12-28).** Until then an anonymous GET of a public route opened a session only to keep a token, sent two cookies and made the response `private`, as Laravel does. Now a page that keeps nothing about who reads it opens no session. A visitor with no session who posts to a public route is checked by `RequestOriginChecker`, and only a request that proves its origin passes: with no `Sec-Fetch-Site`, no `Origin` and no `Referer` it gets 403 `csrf_token_mismatch`. From the first thing that has to be kept, such as a login or a flash message, the visitor has a session, and the token is asked as before. `AccessGate::checksTheOriginAlone()` is the one place that decides it, and it is true only with the verifier of the framework: a host binds its own, and there nothing changes.
- **The CSRF storage does not read the `RequestStack`.** The framework kernel has a `request_stack` (FW-001), but `SessionTokenStorage` and `SameOriginCsrfTokenManager` would take the session from the stack's request. The CSRF storage reads the injected `Session` instead, so it is always the hardened one, and the manager is built per request so its namespace callable reads that request explicitly. This fits the PHP request model only (see the limit above).
- **The CSRF check is joined to the Origin check and does not replace the token.** `SameOriginCsrfTokenManager` replaces the token with Origin, `Sec-Fetch-Site` and an optional double-submit cookie. Laravel 13 also lets a `same-origin` request skip the token. The framework keeps the token because a client that sends no `Sec-Fetch-Site` (a browser without the header, a script) must not get a weaker check, and because the Inertia client already sends the token.
- **`Origin: null` is a mismatch.** Symfony treats the string as a missing header. Browsers send it from sandboxed and cross-origin redirect contexts, so a rejection costs nothing and closes a gap.
- **`same-site` is a mismatch.** A request from a sibling subdomain is not the same origin. Laravel also rejects it unless an application opts in. The framework has no such option.
- **No double-submit cookie.** It needs a client script, and the Inertia client already reads the session-bound `XSRF-TOKEN`.
- **The `SameOriginCsrfTokenManager` class is not used.** It is `final`, needs a `RequestStack`, keeps its origin logic private, and changed its response hooks between 7.4 and 8.1.
- **`#[Csrf]` is not `#[IsCsrfTokenValid]`.** The Symfony attribute lives in `symfony/security-http`, which needs a firewall, and runs after argument resolution. The framework check must run inside the access gate (FW-020), before route middleware and argument resolution, and must work on hosts.
- **403, not 419.** 419 is Laravel's status for an expired page and is not a Symfony status. The envelope code carries the reason.
- **The `XSRF-TOKEN` cookie is a documented exception of the Inertia layer.** The name, the readable (not `HttpOnly`) cookie and the `X-XSRF-TOKEN` header come from the axios convention that the client uses. Laravel encrypts the value, and the framework has no encrypter. The masked token is not a secret that the cookie hides: a script on the same origin can read the page prop as well. The cookie is written with Symfony's `Cookie`, with `Secure` on HTTPS, `SameSite` and `Path`.
- **Validation errors are not in the flash bag.** They need the client's per-field map and optional bag name. The own class is limited to that and is the only own storage left in this area.
- **`security-core` is listed in `require`.** The framework's own classes do not import it. It is listed so both packages carry the same constraint and cannot be resolved on different lines.
- **The Moodle flash source.** Moodle already queues notices through its own notification queue. The adapter, not the framework, merges that queue into the `flash` prop on the way out, so a developer sees one list. The framework carries no code for it.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| `Session` from Symfony, `setSession()` in the listener, `$request->getSession()` works, a host session is kept, a sub-request has its session too | `tests/Http/Session/RequestSessionListenerTest` | coded |
| Resolver never loosens a hardened ini value (the stricter `SameSite` wins, `None` only by explicit option with `Secure`), states `cache_limiter` and `cache_expire`, resolves `cookie_secure` from `isSecure()` behind a trusted proxy, passes no `use_only_cookies` and no `use_trans_sid`, and forces both outside the storage | `tests/Http/Session/SessionOptionsResolverTest` | coded |
| Storage choice per target; an active session on the standalone target throws; headers already sent throws; the mock storage only in environment `test` or by explicit option, and a CLI SAPI otherwise throws | `tests/Http/Session/SessionStorageFactoryTest` | coded |
| Native storage opens with the resolved options in a real web SAPI (new case `nativeStorageUsesResolvedOptions`) | `tests/Http/Session/NativeSessionWebSapiTest` | coded |
| Over real HTTP: the session cookie is `HttpOnly` and `SameSite=Lax`, `Secure` on HTTPS and behind a trusted proxy and not on HTTP, a used session answers `Cache-Control: private`, and a stricter ini value is not loosened | `tests/Http/Session/SymfonySessionIntegrationTest` | coded |
| No `new PhpBridgeSessionStorage` in `src/`; a standalone with an active session throws; a host gets only a `HostSessionStorage` | `tests/Architecture/NoRawPhpBridgeStorageTest` | coded |
| Save step runs last and only when the session is started | `tests/Http/Session/SaveSessionListenerTest` | coded |
| Private, must-revalidate, max-age 0 on a used session; untouched when unused; opt-out header honoured and always removed | `tests/Http/Session/SessionCacheControlListenerTest` | coded |
| A response with the session cookie or the CSRF cookie is never cacheable by a shared cache; a Moodle or WordPress response that carries `_middag_csrf_token` and used no `Session` is `private` | `tests/Http/Session/SymfonySessionIntegrationTest (aUsedSessionAnswersPrivateWithASingleCacheControlHeader)`, `tests/Http/Session/SessionCacheControlListenerTest (aCsrfTokenAttributeMakesAResponseThatUsedNoSessionPrivate)`, `tests/Http/Inertia/XsrfCookieListenerTest` | coded |
| `FlashBag::add()` appends; `FlashMessages::fromArray()` accepts `all()`; `AutoExpireFlashBag` expires after one request; no session started without a previous session | `tests/Http/Session/FlashBagSemanticsTest` | coded |
| Validation errors survive one redirect, with and without a bag name, and are deleted on read | `tests/Http/Session/FlashedErrorsTest` | coded |
| On a host the attribute and flash bags use storage keys of the plugin, so the flash messages, flashed errors and intended URL of one plugin are not consumed by another; the standalone composition keeps Symfony's keys | `tests/Http/Session/SessionBagKeysTest` (`aHostSessionUsesThePluginBagKeys`, `theStandaloneSessionKeepsTheDefaultKeys`) | coded |
| On a host the attribute and flash bags use storage keys of the plugin, so the flash messages, flashed errors and intended URL of one plugin are not consumed by another, in one process with two plugins | `tests/Kernel/TwoComponentsOneProcessTest` (`flashOfOneComponentIsNotConsumedByTheOther`, FW-016) | coded |
| Host storage and session: with `supportsRegenerate()` false, `regenerate`, `invalidate`, `migrate` throw before any change; with it true they change the id and keep the data; `start()` and `getBag()` throw when the host session is closed; `save()` is empty or persists according to `supportsSave()` | `tests/Http/Session/HostSessionTest` | coded |
| Same host-storage cases as the reusable kit that adapters extend (`Http\Session\Conformance\HostSessionStorageConformanceTestCase`, FW-024) | `tests/Conformance/HostSessionStorageDefaultsTest` | coded |
| `src/` has no own session interface, `NativeSession`, `ArraySession` or start middleware | `tests/Architecture/SessionContractRemovalTest` | coded |
| Session and CSRF run as listeners and pass the same security cases as the verifier port | `tests/Http/Session/SessionCsrfListenerParityTest` | coded |
| Token storage works over the injected `Session` without a `RequestStack`; `clear()` removes only `_csrf/` keys | `tests/Http/Security/SessionCsrfTokenStorageTest` | coded |
| The manager is never built with defaults; namespace follows `isSecure()` behind a trusted proxy; the session opens with the hardened options | `tests/Http/Security/CsrfTokenVerifierFactoryTest` | coded |
| Token is masked differently on every call and validates; the stored value is fixed until `clear()`; the cookie value is never the stored token | `tests/Http/Security/CsrfMaskingTest` | coded |
| A token made on HTTP is refused on HTTPS | `tests/Http/Security/CsrfMaskingTest (aTokenMadeOnHttpIsRefusedOnHttps)` | coded |
| No `new CsrfTokenManager()` without all three arguments, and no `NativeSessionTokenStorage`, in `src/` | `tests/Architecture/CsrfNoDefaultsTest` | coded |
| No class in `src/` binds a permissive CSRF verifier; the harness stub lives only in `tests/` | `tests/Architecture/NoPermissiveCsrfVerifierInSrcTest` | coded |
| Login and logout rotate the token through `storage->clear()` | `tests/Http/Auth/SessionAuthenticatorCsrfRotationTest` | coded |
| The login and logout responses carry the rotated token in the `XSRF-TOKEN` cookie | `tests/Http/Auth/SessionAuthenticatorCsrfRotationTest (theLoginResponseCarriesTheRotatedToken)` | coded |
| A login rendered in place has a stale `csrfToken` prop that is refused with 403 `csrf_token_mismatch`, and the cookie token works | `tests/Http/Security/CsrfInPlaceLoginTest` | coded |
| A session cookie from before logout does not authenticate after it | `tests/Http/Auth/SessionAuthenticatorCsrfRotationTest (anOldSessionCookieDoesNotAuthenticateAfterLogout)` | coded |
| Gate order login, capability, CSRF with the verifier port; the CSRF token id of the route (FW-020) | `tests/Http/Security/AccessGateTest` (`loginThenCapabilityThenCsrf`, `csrfUsesTheTokenIdOfTheRoute`) | coded |
| Unsafe methods only; token read from both headers and from `_token` in form and JSON bodies | `tests/Http/Security/CsrfTokenReaderTest (readsBothHeadersAndTheTokenFieldOfFormAndJsonBodies)` | coded |
| A POST overridden to a safe method is not safe | `tests/Http/Security/CsrfTokenReaderTest (anOverriddenPostIsNotSafe)` | coded |
| A host `candidates()` adds its own sources, and any valid candidate wins over an invalid one | `tests/Http/Security/CsrfTokenReaderTest (aHostCandidateIsAcceptedAndAValidCandidateBeatsAnInvalidOne)` | coded |
| An `X-XSRF-TOKEN` of another id does not hide a correct `_token` | `tests/Http/Security/CsrfTokenReaderTest (anAutomaticXsrfHeaderDoesNotMaskTheCorrectToken)` | coded |
| Token shared as prop and request attribute after the gate, never on an opted-out route | `tests/Http/Security/CsrfTokenShareListenerTest` | coded |
| An app without an authenticator and with a session refuses a POST without a token with 403 `csrf_token_mismatch` | `tests/Integration/CsrfWithoutAuthenticatorTest` | coded |
| A public page opens no session for a visitor without one, and the verifier of a host is asked as before | `tests/Http/Security/CsrfTokenShareListenerTest` (`aPublicPageOpensNoSessionForAVisitorWithoutOne`, `aPageThatAsksForLoginAndTheVerifierOfAHostKeepTheToken`) | coded |
| Without a session, a public form is accepted only from the origin of the application; with one, it needs the token | `tests/Integration/StandaloneSessionAuthenticatorTest` (`aFormOfAPublicPageIsProtectedByTheOriginOfTheRequest`, `aVisitorThatHasASessionStillNeedsTheToken`) | coded |
| 403 with `error=csrf_token_mismatch` on the three targets | `tests/Http/Security/CsrfFailureRendersForbiddenTest` | coded |
| `#[Csrf(disabled: true)]` skips the check and never starts the session; `#[Csrf(id:)]` checks that id; method beats class | `tests/Http/Attribute/CsrfTest` | coded |
| An opt-out on an ancestor, in a trait or on an inherited method is ignored; a closure can carry the attribute | `tests/Http/Attribute/CsrfTest (anAncestorOrTraitOptOutIsIgnored)` | coded |
| Origin check: `Sec-Fetch-Site`, `Origin`, `Referer`, `Origin: null`, `same-site`, no header; a mismatch with a valid token is refused; a match without a token is refused | `tests/Http/Security/CsrfSameOriginTest` | coded |
| `XSRF-TOKEN` cookie: `Secure` on HTTPS and behind a trusted proxy, `SameSite`, `Path`, not `HttpOnly`, one cookie, same value as the prop | `tests/Http/Inertia/XsrfCookieListenerTest` | coded |
| Verifier port: an authenticator with no verifier fails the boot (FW-020); kit for Moodle sesskey and WordPress nonce verifiers, including `isRequestValid()` for a safe method, a missing token and a divergent origin (`Http\Security\Conformance\CsrfTokenVerifierConformanceTestCase`, FW-024) | `tests/Conformance/CsrfTokenVerifierDefaultsTest` | coded |
| Stateless host requests: `isRequestValid()` stays final; the protected `statelessRequestIsValid()` (null by default, not implemented in `src/`) is consulted after the safe-method check and before the origin check, only when the wiring gave the verifier a `HostSessionStorage` (`useHostSession()`, final) and `hostSessionActive()` is false; `true` accepts a cross-origin request, `false` refuses, `null` falls back to the origin check and the token, with the host session open a cross-origin request is refused without consulting the hook, and with an ambient credential (Basic, Digest, Negotiate or NTLM in any case, or `PHP_AUTH_USER`, `PHP_AUTH_DIGEST`, `AUTH_TYPE`, `REMOTE_USER`) a cross-origin request is refused and a same-origin one reaches the hook, while a `Bearer` header does not count as ambient; with the host session closed, `RequestSessionListener` attaches no session and `FlashShareListener` neither reads nor consumes the flash; kit cases for a POST without a token with the host session open and closed (`AccessInvariantConformanceTestCase`, FW-024) | `tests/Http/Security/CsrfStatelessHookTest`, `tests/Http/Security/CsrfHostSessionWiringTest`, `tests/Http/Session/HostSessionClosedListenersTest`, `tests/Conformance/AccessInvariantTest` | coded |
| `symfony/security-csrf` and `symfony/security-core` in `require`, same constraint `^7.4 \|\| ^8.1` | `tests/Architecture/CsrfDependencyConstraintTest` | coded |
| All of the above pass on Symfony 7.4 (PHP 8.3) and Symfony 8.1 (PHP 8.4) | CI jobs `check (PHP 8.3, lowest)` (Symfony 7.x, resolves 7.4 at the `^7.4` floor, `expect-majors` 7) and `check (PHP 8.4, highest, Symfony 8.1)` (Symfony `~8.1.0`), both gated by the `ci-gate` job | coded |

## Consumer impact

- **middag-io/moodle:**
  - behaviour change: a web service request with `wstoken` and no Moodle cookie session, accepted by the verifier's stateless hook, is no longer refused by the origin check, so a legitimate cross-origin client (CORS) works;
  - ships a storage that extends `PhpBridgeSessionStorage` and implements `HostSessionStorage`, with `hostSessionActive()` answering from the host's session manager, and builds a `HostSession` over it; `supportsRegenerate()` and `supportsSave()` are false, so `regenerate`, `migrate` and `invalidate` are blocked, `start()` fails loud, `save()` is empty;
  - registers `SessionCacheControlListener`, so a response that embeds the sesskey token is `private`;
  - the Moodle session class that lives in the boilerplate moves into the adapter, built on this storage;
  - binds a verifier that extends `AbstractCsrfTokenVerifier` over `sesskey` and adds the `sesskey` value to `candidates()`, so a native form that posts `sesskey` is accepted; the framework gives the same 403 and `csrf_token_mismatch` code;
  - builds each plugin's attribute and flash bags with storage keys of the plugin;
  - the flash sharing step also merges the host notification queue into the `flash` prop;
  - route attributes `#[Csrf(id:)]` have no effect there beyond opt-out;
  - test classes extend `HostSessionStorageConformanceTestCase` and `CsrfTokenVerifierConformanceTestCase` (FW-024).
- **middag-io/wordpress:**
  - behaviour change: a REST request with no WordPress cookie session and no HTTP Basic credentials (a bearer header, a token without a cookie) that the verifier's stateless hook accepts is no longer refused by the origin check. An application password, sent as HTTP Basic, is unchanged: accepted from the same origin, refused cross-origin;
  - ships a host session storage over its own persistence (user meta, or a transient for an anonymous visitor), with no native `session_start()`, and implements `HostSessionStorage` with `supportsRegenerate()` and `supportsSave()` set by what that store does; the Symfony `Session` (a `HostSession`) and the Symfony `FlashBag` ride on it, with bag storage keys of the plugin, and validation takes the 303 path; its save listener persists on every request type, so what a sub-request wrote is kept (adapter test `aSubRequestPersistsItsSessionWrites`);
  - registers `SessionCacheControlListener`, so a response that embeds the nonce token is `private`;
  - binds a verifier that extends `AbstractCsrfTokenVerifier` over the nonce, with the token id as the nonce action, adds `_wpnonce` and `X-WP-Nonce` to `candidates()`, and gets the same gate, 403 and `XSRF-TOKEN` cookie;
  - sets trusted proxies and hosts through the composition when it runs behind a proxy;
  - test classes extend `HostSessionStorageConformanceTestCase` and `CsrfTokenVerifierConformanceTestCase` (FW-024).
- **Demo:**
  - the standalone target uses `SymfonyCsrfTokenVerifier`, the `Session` service and the three session listeners through the default composition (FW-025);
  - the same end-to-end suite asserts the 403 with `csrf_token_mismatch` on all three targets;
  - `domain/` reads flash and session through the Symfony types only.
- **Boilerplates:**
  - the Moodle boilerplate drops its own session class and inherits the adapter's storage and verifier;
  - the WordPress boilerplate documents `#[Csrf(disabled: true)]` for REST endpoints that authenticate by token, on the concrete controller class or method;
  - both mark webhook routes with `#[Csrf(disabled: true)]` and never share the token of an opted-out route.
