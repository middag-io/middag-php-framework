---
title: 'Infrastructure services over Symfony contracts: hasher, mail, HTTP client, cache, translation, HMAC'
status: accepted
date: 2026-12-04
last-updated: 2026-12-28
lang: en
domains: [framework, security, infrastructure, ports]
deciders: [leadership]
decision: 'Password hashing, mail, HTTP, cache and translation use the contracts of the Symfony components; hosts supply only a transport, a destination guard, a cache adapter or a translator behind those contracts; the HMAC verifier stays a small own primitive and gains a verifyFresh() that binds the timestamp to the signed payload.'
related: [FW-008, FW-011, FW-015, FW-016, FW-022, FW-024, FW-025]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/bridge-contracts.md]
---

# FW-023: Infrastructure services over Symfony contracts: hasher, mail, HTTP client, cache, translation, HMAC

## Context

Six infrastructure services sit behind ports the framework declares for itself. Each port copies a Symfony name or a Symfony shape and drops part of its behaviour:

- **Password hasher.** The framework has its own `PasswordHasherInterface` and its own `NativePasswordHasher` (the same short name as Symfony's class). The interface already copies Symfony's shape: `verify($hashedPassword, $plainPassword)`, `#[\SensitiveParameter]`, a 4096-byte limit and `needsRehash()`. What the own class lacks is the pre-hash: it calls `password_hash($plain, PASSWORD_DEFAULT)` directly, and bcrypt reads at most 72 bytes and stops at a NUL byte, so two long passwords with the same first 72 bytes verify as equal. Two types for one job also give a host two places to look.
- **Mail.** `MailerInterface`, `Mail`, `Address`, `Attachment` and `NullMailer` mirror `symfony/mailer` and `symfony/mime` without an envelope, IDN and RFC 2047 encoding, signing, events or a DSN. A standalone application cannot move to SMTP or an API without new code. The real limits are in the hosts: Moodle's `email_to_user()` takes user objects, has no Cc/Bcc and one attachment; WordPress's `wp_mail()` has its own signature.
- **HTTP client.** The framework builds a PSR-18 client over Symfony's HTTP client, with no destination guard. A host adapter that wraps `wp_remote_request` or a Guzzle-shaped API returns `null` on failure and decodes 4xx/5xx without throwing. A guard that checks a destination once and lets the client resolve DNS again has a DNS rebinding hole. A retry policy class copies what `RetryableHttpClient` does.
- **Cache.** The default is a PSR-16 cache over `ArrayAdapter`, a cache that never hits across requests. Each host re-implements PSR-16 by hand: Moodle ignores TTL; WordPress keeps a generation counter to clear a group.
- **Translation.** `TranslatorInterface` has the name of Symfony's contract with another method (`get($key, $component, $params)`). A `@internal` bridge exists only to map it back. A host also has to answer "does this string exist?", which Symfony's contract does not ask: Moodle returns `[[key]]` for a missing string, and the validation serializer must know when to fall back to the default text.
- **HMAC.** `HmacSignatureVerifier::verify()` and `isFresh()` are two separate calls. A caller that forgets `isFresh()` has no replay protection. A caller that passes a timestamp from a header that is not inside the signed material has none either, because a replayed request only changes the header. Several providers send no timestamp at all (GitHub `X-Hub-Signature-256`, Jira).

A Symfony name must mean Symfony behaviour. Where the framework needs different behaviour, the class gets its own name and the difference is written down here.

## Decision

### Dependencies

`composer.json` `require` gains `symfony/password-hasher`, `symfony/mailer`, `symfony/mime`, `symfony/event-dispatcher` and `symfony/translation`, each `^7.4 || ^8.1`, and `egulias/email-validator` `^4.0`. `symfony/mailer` requires `egulias/email-validator`, `psr/event-dispatcher` and `symfony/event-dispatcher` (its own `require`, not `suggest`; `symfony/mime` lists it only as a dev dependency), so the framework lists them itself instead of relying on the transitive pull. The `symfony/mailer` line leaves `suggest` when the package moves to `require`. The full packages are required next to `symfony/event-dispatcher-contracts` and `symfony/translation-contracts`. `symfony/mime` brings the intl and mbstring polyfills. These weigh on hosts that embed `vendor/`; they are accepted, and FW-011 covers the prefixing and collision rules. The 8.1 line of these packages needs PHP 8.4.1 or higher, the 7.4 line PHP 8.2 or higher, so the framework's own `php` constraint decides which line a host gets; the clauses below hold on both lines. `symfony/cache`, `symfony/http-client` and `symfony/translation-contracts` are already required. Nothing else is added: `symfony/webhook` is not used (see Deliberate exceptions).

Own classes that mirror these components do not exist: no hasher interface or hasher, no `Mail*` value objects, no `NullMailer`, no `RetryPolicy`, no `FallbackTranslator`, no `SymfonyTranslatorAdapter`, no framework translator interface with `get()`. `Middag\Framework\Security\NativePasswordHasher` and `Middag\Framework\Http\Retry\RetryPolicy` do not exist.

### Password hasher

- The port is `Symfony\Component\PasswordHasher\PasswordHasherInterface`. The standalone default is `Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher` with its own defaults (bcrypt, cost 13). The framework wires it under the interface alias and under the class name as service id.
- The vendor class already pre-hashes. For bcrypt, when the password is longer than 72 bytes or contains a NUL byte, `hash()` and `verify()` both apply `base64_encode(hash('sha512', $password, true))` first (`NativePasswordHasher.php:80-81` and `:95-96`, identical in 7.4 and 8.1). The framework adds no code for this and does not wrap the hasher. A test proves the behaviour on both versions, so a later change in the vendor shows up in CI.
- `PasswordHasherInterface::MAX_PASSWORD_LENGTH` is 4096 bytes. `hash()` throws `InvalidPasswordException` above it and `verify()` returns false. Every framework form and DTO that accepts a password declares `#[Assert\Length(max: PasswordHasherInterface::MAX_PASSWORD_LENGTH, countUnit: Length::COUNT_BYTES)]`. `Length` counts codepoints by default, and the hasher counts bytes, so without `countUnit` a multibyte password under 4096 codepoints could pass the 422 and still throw `InvalidPasswordException`. With bytes counted on both sides, a long input is a 422 and not an exception.
- Authenticators call `needsRehash()` after a successful `verify()` and store the new hash when it returns true.
- A host with its own credential store implements the same Symfony interface in its adapter, only when a real use case exists. `MigratingPasswordHasher` (a final Symfony class) is the documented way to move hashes from a host algorithm to the native one. The framework ships neither.
- Argument order is Symfony's: `verify($hashedPassword, $plainPassword)` (the same order the framework's contract already has). The "Coming from Laravel" page says Laravel's `check($value, $hashedValue)` has the order reversed.

### Mail

- The port is `Symfony\Component\Mailer\MailerInterface`. The message is `Symfony\Component\Mime\Email`. The framework binds `Symfony\Component\Mailer\Mailer` over a `TransportInterface`. The `Mailer` receives the `event_dispatcher` service (FW-007 registrar) when bound and `null` otherwise, and receives the Messenger bus only when the component wants queued mail (FW-008).
- **Standalone default:** `Transport::fromDsn('null://null', $dispatcher, null, $logger)`, so mail is dropped without an error. A component sets a real DSN in the `mailerDsn` option of the standalone composition (FW-025). The framework does not read mail credentials from the environment.
- **Host transport.** A host delivers by implementing `TransportInterface`. The framework ships `Middag\Framework\Mail\Transport\AbstractHostTransport extends AbstractTransport` with a `final protected doSend(SentMessage $sent): void`:
  1. `$sent->getOriginalMessage()` must be an `Email`. Any other `RawMessage` throws `Symfony\Component\Mailer\Exception\TransportException` naming the class, before anything is sent. (Symfony's `Envelope::create()` already refuses a bare `RawMessage` with no explicit envelope, `Envelope.php:36-41`; a `RawMessage` subclass or an explicit envelope reaches the transport, so the transport checks too.)
  2. `$sent->getEnvelope()->getRecipients()` must all be in `acceptedRecipients(Email $email): list<Address>`. For an `Email`, Symfony derives the envelope recipients from the To, Cc and Bcc headers (`DelayedEnvelope.php:60-69`), so a Bcc header counts. The default accepted list is To plus Cc. A host overrides it with what it can deliver. Any envelope recipient outside that list (a Bcc given only through the envelope, an address added by a listener) throws `TransportException` naming the address. Nothing is sent and nothing is partly sent.
  3. The subject and every header value of the `Email` must contain no CR or LF. Symfony encodes a CR/LF subject as RFC 2047 and does not refuse it, and the host function receives `getSubject()` as a plain string, so the transport refuses it. A violation throws `TransportException` naming the header, before anything is sent. (Symfony's own header classes already refuse CR/LF in an address or a header name.)
  4. Then it calls `abstract protected function deliver(Email $email, Envelope $envelope): void`.
  The host's `deliver()` throws `TransportException` for anything else the host cannot do (Moodle: Cc/Bcc, more than one attachment, attachment outside dataroot or tempdir, inline `cid` images; WordPress: its own list). Failure is always explicit, never a silent drop.
- Mail events (`MessageEvent`, `SentMessageEvent`, `FailedMessageEvent`) come from `AbstractTransport::send()` (`AbstractTransport.php:75`, `:92`, `:98`, same in 7.4 and 8.1) and need no framework code.

### HTTP client

- **Contract.** `Symfony\Contracts\HttpClient\HttpClientInterface`. PSR-18 is derived: `HttpClientFactory::createPsr18(HttpClientInterface $client): Psr18Client` returns `new Psr18Client($client)`. `HttpClientFactory::create(array $options = [], ?string $baseUri = null, ?RetryStrategyInterface $retry = null, int $maxRetries = 3, bool $allowPrivateNetwork = false): HttpClientInterface` builds the standalone stack. `$allowPrivateNetwork` is the one opt-out of the destination guard, and it exists on the factory only: a component that calls a service on `10.x` or `localhost` builds its client with `true`, and no composition option or environment variable turns the guard off. Domain code type-hints `HttpClientInterface` (or `Psr\Http\Client\ClientInterface`); it never type-hints a framework class.
- **Failure rules are Symfony's.** A transport failure or a refused destination throws `TransportExceptionInterface`. A 4xx or 5xx status throws when the content or status is read, unless `getContent(false)` is used. No adapter returns `null` or a decoded error body.
- **Standalone default stack**, outermost first: `RetryableHttpClient` (only when a strategy is given) over `GuardedHttpClient` with `DefaultDestinationGuard` (the framework's own guard, because the kit's `$resolve` seam and the per-hop pin need it; left out only when `$allowPrivateNetwork` is true) over `HttpClient::create($options)`. The guard sits inside the retry decorator, so every retry attempt passes the guard again. The standalone composition does not set a proxy, and it sets the default option `no_proxy='*'` unless the caller passes `proxy`, because Symfony reads `HTTP_PROXY` in the CLI and the proxy would resolve the host itself and bypass the check (`HttpClientSsrfTest::theOptOutClientIgnoresTheProxyOfTheEnvironment`). With a proxy, the guard still checks the destination of every hop and skips the `resolve` pin (the proxy resolves the host); a proxy given by name is resolved through the guard's DNS seam before the request and handed to the transport as the address the guard accepted, so the transport never resolves it; on connect the guard accepts only the proxy's own address. If the connected address is not the proxy's, the connection is checked as an ordinary destination and refused (fail-closed).
- **Factory options at the guard.** With the guard on, `HttpClientFactory::create()` applies `base_uri` and `max_redirects` to the guard as well as to the transport. The guard resolves a relative URL against the base URI before the destination check, so a private base URI is still refused, and its redirect loop honours `max_redirects` (0 returns the 3xx). The transport is always called with `max_redirects` 0; other options reach only the transport.
- **Retry.** `RetryableHttpClient` with a `RetryStrategyInterface` is the one retry mechanism; the framework has no retry policy class. There is no retry by default: the factory adds `RetryableHttpClient` only when the component passes `$retry`. A component that wants Symfony's behaviour passes `new GenericRetryStrategy()`, whose defaults are `DEFAULT_RETRY_STATUS_CODES` (423, 425, 429, 502 and 503 retry for any method; transport errors, 500, 504, 507 and 510 retry for idempotent methods only), delay 1000 ms, multiplier 2.0 and jitter 0.1. A component passes its own `GenericRetryStrategy` arguments for a cap (`maxDelayMs`) or other codes. A `Retry-After` header wins over the strategy delay (`RetryableHttpClient.php:158` and `:178`), as the server knows its own limit. With the default `GenericRetryStrategy`, a POST is not retried on 500 or 504, nor on a failure after the connection was made; it is retried on a DNS failure or a refused connection, because Symfony retries any method when `primary_ip` is empty (`RetryableHttpClient.php:106`). With the native transport behind a proxy `primary_ip` is empty too, so `assertConnected()` does not run there and a POST may be repeated after it was sent. A refusal of the guard is final: the factory asks the strategy only about other failures, so a refused redirect, or a refused connected address, is not asked again (`FinalRefusalRetryStrategy`, `@internal`). A component that wraps a guarded client in its own `RetryableHttpClient` keeps Symfony's rule there, and its strategy decides. With the native transport behind a proxy, where `primary_ip` is empty, Symfony retries without asking any strategy, a refusal included. `max_duration` is the time of the whole call, with its redirects, retries and waits: after a redirect the guard reports the time that is left, which is what `RetryableHttpClient` counts from.
- **Host decorator.** A host guards destinations with `Middag\Framework\Http\Client\GuardedHttpClient` (`@api`, `final`, implements `HttpClientInterface` and `ResetInterface`), configured with a host `DestinationGuardInterface`:

  ```php
  interface DestinationGuardInterface
  {
      /** @throws TransportExceptionInterface when the destination is refused */
      public function pin(string $host, string $url): string;          // the IP the request must connect to

      /** @throws TransportExceptionInterface */
      public function assertConnected(string $ip, string $url): void;  // the IP curl actually used
  }
  ```

  The guard throws `Symfony\Component\HttpClient\Exception\TransportException` or a host exception that implements `TransportExceptionInterface` (Moodle: a typed `MoodleTransportException`; WordPress: `TransportException`), as `NoPrivateNetworkHttpClient` throws its own `TransportException`, so callers catch one interface.

  `GuardedHttpClient` owns the one redirect loop of the framework's host decorators:
  - it calls the inner client with `max_redirects` set to 0 and follows redirects itself through `AsyncResponse` and `AsyncContext::replaceRequest()`, so it can inspect every hop;
  - before the first request and before every followed redirect it calls `pin($host, $url)` and sets `$options['resolve'][$host] = $ip`, so the connection goes to the address that was checked and DNS is not resolved a second time (a DNS rebinding attacker gets one answer, the one that was checked). The `resolve` option is part of the contract (`HttpClientInterface.php:65-66`, "SHOULD replace DNS resolution"), and the conformance test proves the transport honours it;
  - it calls `assertConnected()` from `on_progress` when `primary_ip` appears or changes, as Symfony's class does;
  - it drops `Authorization` and `Cookie` headers and credentials options when a redirect leaves the original scheme, host and port; every other header follows, and a 307 or 308 to another origin sends the body again, as in Symfony (`FollowRedirectsTrait.php` in 8.1, `NoPrivateNetworkHttpClient.php` in 7.4) and the Fetch standard. This is parity, not an exception: a secret in another header (`X-Api-Key`, an HMAC signature) reaches the destination the server chose, and a caller that must keep it passes `max_redirects: 0` and follows the redirect itself;
  - it refuses a hop from HTTPS to HTTP with a `TransportException` that names both origins (scheme, host and port, never the path or the query), even to the same host (see Deliberate exceptions);
  - it decodes a percent-encoded host before `pin()`, the `resolve` key and the transport see it, so all three agree on one name; a host that is not a valid name once decoded is refused;
  - it calls `assertConnected()` for every hop, also when the hop reports the address of the previous one;
  - it follows Symfony's method rule on a redirect: 303 turns any method into GET (HEAD stays HEAD), and 301 and 302 turn POST into GET. When the method turns into GET it drops the body and the `Content-Length`, `Content-Type` and `Transfer-Encoding` headers (`FollowRedirectsTrait.php:90-100` in 8.1, `NoPrivateNetworkHttpClient.php:163-174` in 7.4);
  - it respects the caller's `max_redirects`: 0 or less follows nothing, and more hops than the limit stop the loop as in Symfony (`FollowRedirectsTrait.php:36`, `:118` in 8.1; `NoPrivateNetworkHttpClient.php:126`, `:192` in 7.4);
  - the host guard decides what "refused" means (Moodle: proxy settings with `proxybypass` and `curl_security_helper` plus the plugin helpers; WordPress: `wp_http_validate_url()`, which consults `http_request_host_is_external`, plus `WP_HTTP_BLOCK_EXTERNAL` and `WP_ACCESSIBLE_HOSTS`).
  A host that writes its own decorator instead of using `GuardedHttpClient` must pass the same conformance test and states why.
- **Own loop, reviewed each MAJOR.** Symfony's redirect loop is not an extension point. In 8.1 it is `Symfony\Component\HttpClient\Internal\FollowRedirectsTrait`, marked `@internal` (`FollowRedirectsTrait.php:23`), used by `NoPrivateNetworkHttpClient`. In 7.4 that trait does not exist: the same loop is written inside `NoPrivateNetworkHttpClient::request()` (`:126-195`). `GuardedHttpClient` therefore copies the behaviour and uses only public API (`AsyncResponse`, `AsyncContext`, `AsyncDecoratorTrait`, the contracts). A test fails when the installed `symfony/http-client` major is not in the list of reviewed majors kept next to the class (7 and 8); raising the list is a code review of the redirect loop against the new vendor code.
- **WordPress specifics.** The WordPress host client is Symfony's HTTP client, guarded as above, with these settings:
  - `cafile` points to the bundle WordPress ships (`wp-includes/certificates/ca-bundle.crt`), and `verify_peer`/`verify_host` follow the `https_ssl_verify` filter, so shared hosting with a stale system CA still works;
  - mutual TLS uses the native options `local_cert`, `local_pk` and `passphrase`;
  - the filters `pre_http_request`, `http_request_args` and `http_response` do not fire, and a plugin test suite uses `Symfony\Component\HttpClient\MockHttpClient` instead (a deliberate exception below).
- **Moodle specifics.** The Moodle HTTP client is `GuardedHttpClient` with a Moodle guard; it has no Guzzle-shaped surface. The proxy (`$CFG->proxyhost`, `proxybypass`) goes in through the client options. With a proxy active and the host outside `proxybypass`, the proxy resolves the name, so the `resolve` pin has no effect and `primary_ip` is the proxy's address. In that case `pin()` validates the URL only, `assertConnected()` accepts the proxy's IP, and protection against DNS rebinding passes to the proxy, which must block private destinations itself. For a host inside `proxybypass`, or with no proxy, the full rules apply.

### Cache

- The port is `Psr\SimpleCache\CacheInterface` (PSR-16) and `Symfony\Contracts\Cache\CacheInterface` (`get($key, $callback)` with stampede protection), both served from one bound `Symfony\Component\Cache\Adapter\AdapterInterface`, service id `cache.app`.
  - `cache.app` is the adapter the plugin or host binds. Both contracts, and `AdapterInterface`, are served by a guard of the framework over it (amendment of 2026-12-28; `cache.app` was aliased to them directly). A pool that is not an `AdapterInterface` or does not implement the Contracts `CacheInterface` is wrapped in `ProxyAdapter` inside the guard. The service `cache.app` itself stays the adapter as it was bound, of its own class.
  - PSR-16 is `new Psr16Cache($pool)` over that guard.
- **A pool that failed is not asked for a while (amendment of 2026-12-28).** After a failure the pool is not asked for 30 seconds, and counts as empty meanwhile: nothing is found, nothing is kept, and the callback of `get()` runs. The number is the container parameter `middag.cache.failure_pause`, which the application may change, and 0 turns the pause off. What was cleared during the pause is cleared when the pool comes back, before anything is read from it. The pause and that list live in the process: another process finds the failure on its own, and there the lifetime of the entry is what ends an old value.
  - A failure is an exception that the pool tells to its logger, as `AbstractAdapter` does with the ones of its backend. A value that was refused, as by a pool that is full, begins no pause, and neither does an entry that cannot be read back. An exception that the pool throws, such as the one of a wrong configuration, reaches the caller as before.
  - The failure of a pool inside another one, as in a `ChainAdapter`, is told to the inner logger and is not seen.
- **The cache stays out of a transaction (amendment of 2026-12-28).** Inside a transaction the guard neither reads nor writes the pool, because what is there may be undone and the code has to see what it just wrote. An entry that is cleared, or stored again, inside a transaction leaves the pool after the outermost commit, and stays when the transaction is undone. The lifetime of the entry ends what was not cleared.
  - The guard reads the `AfterCommitQueue` of the transaction manager (FW-024), found in the container under its class name. The standalone composition binds it. A host that binds its own turns the rule on; without it the cache knows of no transaction and does as before.
  - The standalone composition also sees a transaction opened by hand on the DBAL connection or on its PDO. Its end is not told to anybody, so the pool is not read or written inside it, and an entry is cleared at once. In a host, such a transaction is not seen.
- **Default pool:** `FilesystemAdapter` whose namespace is the component's id (FW-015, Component state: the host component name, or the application id of the standalone composition), directory `<cache directory>/pools/app` when the kernel has a cache directory and `sys_get_temp_dir().'/<id>-cache'` otherwise; `middag` only for a container that knows no component. The standalone composition names its pools `<application id>-<hash of the project directory and environment>`. Binding `cache.app` overrides it. The `test` environment binds `ArrayAdapter` so tests never write to disk. `ArrayAdapter` is never the dev or prod default, because it cannot hit across requests.
- **Host adapters.** A host binds its own adapter before the framework default (`$container->has('cache.app')`). It extends `Symfony\Component\Cache\Adapter\AbstractAdapter` and implements `doFetch`, `doHave`, `doDelete`, `doClear` and `doSave(array $values, int $lifetime)` (`AbstractAdapterTrait.php:56-87`). The constructor is `protected`, so the host class declares its own public one. Rules for every host adapter:
  - **TTL is honoured per item.** `doSave` receives `$lifetime` and the adapter stores the expiry with the value and checks it in `doFetch`/`doHave`. An adapter that ignores TTL fails the conformance test.
  - **Clearing a namespace uses `enableVersioning()`** (`AbstractAdapterTrait.php:276`) when the backend cannot clear by prefix: `clear()` then bumps a namespace version and old keys are never read again.
  - **Moodle:** `MoodleMucAdapter` takes `component` and `area` in its constructor. MUC areas are declared in the consuming plugin's `db/caches.php`, and a library cannot declare them. With no area, the adapter throws at construction; it never falls back to memory. The boilerplate ships the `db/caches.php` definition. An admin may configure the area to expire entries sooner than the item TTL; the adapter documents this as its one exception.
  - **WordPress:** one adapter chooses its backend when it is built. When `wp_using_ext_object_cache()` is true it uses `wp_cache_*`. When false (no persistent object cache, the common case) it uses transients, which carry native expiry and live in the options table. `wp_cache_*` without a drop-in lives only for one request, so it is never used alone. The choice is documented and tested for both backends.

### Translation

- **Port:** `Symfony\Contracts\Translation\TranslatorInterface` (`trans(string $id, array $parameters, ?string $domain, ?string $locale)` and `getLocale()`). The Symfony `domain` is the host component (Moodle component, WordPress text domain). The framework passes this translator straight to the Validator (`ValidatorBuilder::setTranslator()` takes the Contracts type) and to every `TranslatableInterface::trans()`.
- **Existence check.** A second, small, own-named interface:

  ```php
  interface TranslationProbeInterface
  {
      public function has(string $id, ?string $domain = null, ?string $locale = null): bool;
  }
  ```

  `has()` is true when the host catalogue holds an entry for the id, as `MessageCatalogue::has()` is. An entry whose target equals its source counts (the Validator's `validators.en.xlf` has such entries). A host whose lookup echoes the id for a missing string (Moodle returns `[[key]]`) must treat that echo as missing. A translator that cannot tell returns false. The validation error serializer asks `TranslationProbeInterface` first and uses the message's default text when the answer is false or when the translator does not implement the probe.
- **Standalone default:** Symfony's `Symfony\Component\Translation\Translator`. The framework builds it with the locale `en`, fallback locales `['en']`, an `XliffFileLoader` under the `xlf` format, and one resource per file of `<symfony/validator>/Resources/translations/validators.<locale>.xlf` in domain `validators`. A component adds its own resources with a definition in `config/services.php` or a module's `build()` (FW-025 keeps translation resources out of the closed options). The standalone probe is `Middag\Framework\Translation\CatalogueTranslationProbe`, which holds the translator as a `TranslatorBagInterface` and returns `$bag->getCatalogue($locale)->has($id, $domain ?? 'messages')` (`MessageCatalogue::has()` also looks in the fallback catalogue).
- **Host translators** implement the Contracts interface and `TranslationProbeInterface`. For an id the host catalogue does not have, they format the id with `Symfony\Contracts\Translation\TranslatorTrait` (pipe plural by `%count%`, literal placeholders), because the Validator passes message templates as ids and `{{ value }}` placeholders. The host maps `$parameters` to its own format (Moodle `$a`, WordPress `sprintf`).
- **Locale.** The host translator honours `$locale`:
  - Moodle: `get_string_manager()->get_string($id, $component, $a, $locale)` when `$locale` is set. `get_string()` has no `$lang` argument (its fourth parameter is `$lazyload`), so it is called only when `$locale` is null.
  - WordPress: `switch_to_locale()` around the lookup, restored afterwards.
- **`ViolationKeyMap`** stays `@api`. It maps a violation to a short dotted key in the `validators` domain (`validation.not_blank`). Hosts bind it: Moodle string ids accept only identifier characters, so the Validator's English templates cannot be ids. The key is also the message id the client sees on the wire. The container holds one private instance under the id `ViolationKeyMap::class`; the validation error bag, the form engine's messages and the form request resolver take it by constructor and have no default of their own. A host swaps the keys by binding its own instance under that id, as a definition or an alias, built with its own error-code table (`__construct(array $codeRefinements = self::DEFAULT_CODE_REFINEMENTS)`). The standalone translator does not use the map to translate: it resolves the Validator's own templates, and the dotted keys only reach the wire and the probe (an app that wants server-side catalogues by dotted key adds them to `validators`).
- **`TranslatableMessage`.** The Symfony-named class is Symfony's: `Symfony\Component\Translation\TranslatableMessage` (constructor `$message, $parameters, $domain`; getters `getMessage()`, `getParameters()`, `getDomain()`). The framework's own value object that carries an English fallback is `Middag\Framework\Translation\MessageWithDefault` (`key`, `domain`, `params`, `defaultMessage`, `JsonSerializable`, implements `TranslatableInterface`). Validation error maps accept `string|TranslatableInterface`. The serializer reads a Symfony `TranslatableMessage` through its getters and uses the id as fallback text when no default exists. The ui package's `Translatable` is unchanged.

### HMAC signature verifier

The class keeps its own name, `HmacSignatureVerifier`, and is the verification primitive for webhook-style providers. `verify()`, `isFresh()` and `computeSignature()` stay unchanged. `SignatureVerifierInterface` gains one method:

```php
/**
 * @param callable(int $timestamp, string $body): string $buildPayload builds the exact string the provider signed
 */
public function verifyFresh(
    string $secret,
    string $body,
    string $expectedSignature,
    int $timestamp,
    int $toleranceSeconds,
    callable $buildPayload,
): bool;
```

- `verifyFresh()` computes `$payload = $buildPayload($timestamp, $body)`, then checks the signature of that payload in constant time, then `isFresh($timestamp, $toleranceSeconds)`. The timestamp that is tested for freshness is the one that went into the signed string, so a replayer who changes the header breaks the signature.
- `verifyFresh()` calls the builder a second time with `$timestamp + 1` (`- 1` at `PHP_INT_MAX`) and returns false when the payload did not change, so the timestamp must be part of the signed material; digits of the timestamp elsewhere in the body do not satisfy it. The method never throws on attacker-controlled input; an exception from the builder, which is the component's code, propagates.
- It sits next to `verify()` and does not stand in for it. Providers without a timestamp (GitHub `X-Hub-Signature-256`, Jira) use `verify()` only. For them the only replay protection is idempotency on the provider's event id, which is best effort. The docs say so, with a recipe over the Contracts `CacheInterface`: `$cache->get('webhook.'.hash('xxh128', $eventId), function (CacheItemInterface $item) use ($handle) { $item->expiresAfter(86400); return $handle(); }, beta: 0)`. The hash keeps the key free of the characters `{}()/\@:`, which `validateKey()` refuses (`ItemInterface.php:50`, `CacheItem.php:133-143`), and `beta: 0` turns off early recomputation, which would otherwise run the handler again before the expiry (`CacheTrait.php:44`, `:51`). The expiry is explicit, so the window is a decision. The recipe is not a lock: on Moodle MUC and on WordPress transients two concurrent deliveries can both miss, and an entry can expire. The guarantee that holds is a unique key on the event id in the plugin's own database.
- The documented builders: Stripe `fn (int $t, string $b) => "$t.$b"` and Slack `fn ($t, $b) => "v0:$t:$b"`, both with a timestamp in seconds. `isFresh()` compares seconds, so a provider that signs its timestamp in another unit has no documented builder. The framework ships none of them as classes.

## Symfony/Laravel reference

Paths are relative to each package root. 7.4 = the 7.4 line, 8.1 = the 8.1 line. "Same" means identical text at the same line in both.

| Name used | Package, 7.4 / 8.1 | 7.4 file:line | 8.1 file:line | Laravel | Difference 7.4 vs 8.1 |
|---|---|---|---|---|---|
| `PasswordHasherInterface`, `MAX_PASSWORD_LENGTH`, `verify()` order | `symfony/password-hasher` v7.4.25 / v8.1.0 | `PasswordHasherInterface.php:25`, `:32`, `:37`, `:42` | same | `Illuminate\Contracts\Hashing\Hasher::check($value, $hashedValue)`, `Contracts/Hashing/Hasher.php:32` (plain first) | none |
| `Length` counts codepoints by default; `COUNT_BYTES` | `symfony/validator` v7.4.25 / v8.1.13 | `Constraints/Length.php:39`, `:59` | `Constraints/Length.php:38`, `:58` | none | one line shift |
| `NativePasswordHasher`: bcrypt default, sha512 pre-hash in `hash()` and `verify()` | same | `Hasher/NativePasswordHasher.php:28`, `:80-81`, `:95-96` | same | none (no pre-hash) | none |
| Length check | same | `Hasher/CheckPasswordLengthTrait.php:21` | same | none | none |
| `MigratingPasswordHasher` | same | `Hasher/MigratingPasswordHasher.php:25` | same | none | none |
| `MailerInterface::send(RawMessage, ?Envelope)` | `symfony/mailer` v7.4.24 / v8.1.12 | `MailerInterface.php:29` | same | `Illuminate\Contracts\Mail\Mailer::send`, `Contracts/Mail/Mailer.php:48` | none |
| `Mailer` with optional bus and dispatcher | same | `Mailer.php:26-35` | same | none | none |
| `TransportInterface`, `AbstractTransport::send()`, `doSend()`, events dispatched | same | `Transport/TransportInterface.php:32`, `Transport/AbstractTransport.php:61`, `:64`, `:75`, `:92`, `:98`, `:106` | same | none | none |
| `Envelope::create()` refuses a bare `RawMessage` | same | `Envelope.php:36-41` | same | none | none |
| Envelope recipients derived from headers | same | `DelayedEnvelope.php:60`, `:69`; `Envelope.php:84` | same | none | none |
| `SentMessage::getOriginalMessage()`, `getEnvelope()` | same | `SentMessage.php:56`, `:61` | same | none | none |
| `null://` transport | same | `Transport/NullTransportFactory.php:23-24`, `Transport/NullTransport.php:23` | same | none | none |
| `Transport::fromDsn()` | same | `Transport.php:79` | same | none | none |
| `Email::getTo()`, `getCc()`, `getBcc()` | `symfony/mime` v7.4.24 / v8.1.12 | `Email.php:181`, `:205`, `:229` | same | none | none |
| Mailer requires `egulias/email-validator`, `symfony/event-dispatcher` | `symfony/mailer` | `composer.json:20-24` (`symfony/mime ^7.2\|^8.0`) | `composer.json:20-24` (`symfony/mime ^7.4\|^8.0`) | none | mime floor is 7.4 on the 8.1 line; the 8.1 line of mailer, mime, http-client, password-hasher, cache, translation and validator needs PHP `>=8.4.1`, the 7.4 line `>=8.2` (`composer.json` `require.php`) |
| `HttpClientInterface::request()`, option `resolve` ("SHOULD replace DNS resolution") | `symfony/http-client-contracts` v3.8.1 / v3.8.1 | `HttpClientInterface.php:113`, `:65-66` | same | none | none |
| `resolve` option normalised | `symfony/http-client` v7.4.25 / v8.1.13 | `HttpClientTrait.php:224-233` | `HttpClientTrait.php:225-234` | none | one line shift |
| `NoPrivateNetworkHttpClient`: class, constructor | same | `NoPrivateNetworkHttpClient.php:34`, `:51` (`$client, $subnets`) | `NoPrivateNetworkHttpClient.php:30`, `:52` (`$client, $subnets, $allowList`) | none | 8.1 adds `$allowList`; 7.4 has none |
| Host check and `resolve` pin on the first hop | same | `NoPrivateNetworkHttpClient.php:108-109`, `dnsResolve` `:229-262` | `NoPrivateNetworkHttpClient.php:106-107`, `dnsResolve` `:146-179` | none | none in behaviour |
| `primary_ip` check from `on_progress` | same | `NoPrivateNetworkHttpClient.php:116-121` | `NoPrivateNetworkHttpClient.php:116-119` | none | none |
| Per-hop check and `resolve` pin on redirect | same | `NoPrivateNetworkHttpClient.php:126-195`, check at `:160-161`, `replaceRequest` at `:187` | `Internal/FollowRedirectsTrait.php:34`, `onRedirect` at `:87`, `replaceRequest` at `:113`; called from `NoPrivateNetworkHttpClient.php:124` | none | **7.4: no trait, loop inline in `request()`. 8.1: `Internal\FollowRedirectsTrait`, `@internal` (`:23`).** |
| Redirect method rule (303 to GET, HEAD stays; 301 and 302 for POST), content headers dropped, `max_redirects` respected | `symfony/http-client` v7.4.25 / v8.1.13 | `NoPrivateNetworkHttpClient.php:126`, `:163-174`, `:192` | `Internal/FollowRedirectsTrait.php:36`, `:90-100`, `:118` | none | same loop, 8.1 in the `@internal` trait |
| `Psr18Client` | same | `Psr18Client.php:51`, `:58`, `:92` | same | none | none |
| `RetryableHttpClient`, `Retry-After` wins | same | `RetryableHttpClient.php:32`, `:43`, `:158`, `:178` | same | `Illuminate\Http\Client\PendingRequest::retry()`, `Http/Client/PendingRequest.php:672` | none |
| `GenericRetryStrategy` defaults | same | `Retry/GenericRetryStrategy.php:26-37`, `:46`, `:70`, `:93` | same | none | none |
| Contracts `get()`: `$beta` default 1.0, early recomputation; key validation | `symfony/cache-contracts` v3.8.1 / v3.8.1; `symfony/cache` v7.4.25 / v8.1.13 | `CacheTrait.php:44`, `:51`; `ItemInterface.php:50`; `CacheItem.php:133-143` | same | none | none |
| `AdapterInterface` | `symfony/cache` v7.4.25 / v8.1.13 | `Adapter/AdapterInterface.php:25` | same | `Illuminate\Contracts\Cache\Repository` extends PSR-16, `Contracts/Cache/Repository.php:8` | none |
| `AbstractAdapter`, protected constructor | same | `Adapter/AbstractAdapter.php:27`, `:39` | same | none | none |
| `doFetch`, `doHave`, `doClear`, `doDelete`, `doSave`; `@internal` trait; `enableVersioning()` | same | `Traits/AbstractAdapterTrait.php:56-87`, `:22`, `:276` | same | none | none |
| `FilesystemAdapter` | same | `Adapter/FilesystemAdapter.php:19`, `:23` | same | none | none |
| `ArrayAdapter` | same | `Adapter/ArrayAdapter.php:31` | `Adapter/ArrayAdapter.php:32` | none | one line shift |
| `ProxyAdapter` (Contracts `CacheInterface` over a plain pool) | same | `Adapter/ProxyAdapter.php:27` | same | none | none |
| `Psr16Cache` | same | `Psr16Cache.php:28`, `:36` | same | none | none |
| Contracts `CacheInterface::get()` | `symfony/cache-contracts` v3.8.1 / v3.8.1 | `CacheInterface.php:22`, `:47` | same | none | none |
| `TranslatorInterface::trans()`, `getLocale()` | `symfony/translation-contracts` v3.8.1 / v3.8.1 | `TranslatorInterface.php:64`, `:69` | same | `Illuminate\Contracts\Translation\Translator::get`, `Contracts/Translation/Translator.php:15` (no `has()`) | none |
| `TranslatorTrait::trans()` | same | `TranslatorTrait.php:38` | same | none | none |
| `Translator`, `getCatalogue()`, `addLoader()`, `addResource()`, `setFallbackLocales()` | `symfony/translation` v7.4.24 / v8.1.12 | `Translator.php:34`, `:228`, `:99`, `:112`, `:146` | `Translator.php:34`, `:226`, `:100`, `:113`, `:147` | `Illuminate\Translation\Translator::has()`, `Translation/Translator.php:117` | line shifts only |
| `TranslatorBagInterface`, `MessageCatalogueInterface::has()`, `MessageCatalogue::has()` | same | `TranslatorBagInterface.php:19`, `:28`; `MessageCatalogueInterface.php:57`; `MessageCatalogue.php:86` | same | none | none |
| `TranslatableMessage` | same | `TranslatableMessage.php:20`, `:22`, `:39`, `:44`, `:49`, `:54` | `TranslatableMessage.php:20`, `:22`, `:29`, `:34`, `:39`, `:44` | none | getters sit earlier in 8.1 because 7.4 still carries a deprecated `__toString()` (`:29-37`) that 8.1 dropped; the framework never calls it |
| Validator translator and domain | `symfony/validator` v7.4.25 / v8.1.13 | `ValidatorBuilder.php:294`, `:310`; `Resources/translations/validators.en.xlf` | `ValidatorBuilder.php:295`, `:311`; same resource | none | one line shift |
| Signed expiry inside the signed material | `symfony/http-foundation` v7.4.25 / v8.1.13 | `UriSigner.php:60`, hash check `:191`, expiry `:195-203` | `UriSigner.php:60`, hash check `:181`, expiry `:185-193` | `Illuminate\Routing\UrlGenerator::hasCorrectSignature()` `Routing/UrlGenerator.php:461`; `signatureHasNotExpired()` `:507` | same behaviour, lines shift |

Laravel is `laravel/framework` v13.45.0 (`src/Illuminate`). `UriSigner` and Laravel's signed URLs are the model for `verifyFresh()`: the expiry is part of the signed string, so changing it breaks the signature.

## Deliberate exceptions

| Exception | Reason |
|---|---|
| `HmacSignatureVerifier` is an own class with no Symfony equivalent. `symfony/webhook` is not used. | `symfony/webhook` parses an `HttpFoundation` request into a `RemoteEvent` with Symfony's own signature header, and needs one parser per provider and a Messenger consumer. The need here is a primitive that checks a provider's HMAC over a string and does not read a request. The primitive is a few lines of `hash_hmac` and `hash_equals`, and does not age with Symfony. |
| `verifyFresh()` takes a callable and does not stand in for `verify()`. | A plain payload string cannot prove that the timestamp is inside it; a callable that receives the timestamp can. Providers without a timestamp cannot use `verifyFresh()`, so `verify()` stays. |
| `TranslationProbeInterface` is an own interface for `has()`. `TranslatorBagInterface` was evaluated and discarded. | `TranslatorBagInterface::getCatalogue()` must return a `MessageCatalogueInterface`, and the host catalogue is not enumerable at a reasonable cost (Moodle looks strings up one by one in language packs; WordPress has no catalogue object). The standalone `Translator` is a `TranslatorBagInterface`, and the standalone probe delegates to it. |
| `ViolationKeyMap` gives short dotted keys in the `validators` domain. | Moodle string ids accept only identifier characters, so the Validator's English templates cannot be ids. The key is also a stable message id for the client. |
| `MessageWithDefault` is an own class and Symfony's `TranslatableMessage` is not used for validation errors that need a fallback. | Symfony's `TranslatableMessage` has no fallback text. The wire always carries a human string, even when no catalogue has the key. |
| `GuardedHttpClient` has its own redirect loop. | Symfony's loop is `@internal` in 8.1 and absent as a trait in 7.4. A decorator for hosts needs the per-hop hook and the `resolve` pin, and must not depend on an `@internal` class. The loop is reviewed at each MAJOR of `symfony/http-client` (test below). |
| The standalone default is `GuardedHttpClient` with `DefaultDestinationGuard`, not Symfony's `NoPrivateNetworkHttpClient`. | The standalone uses the same guard and decorator the hosts use, so one conformance kit covers both, and the per-hop `resolve` pin and the connected-IP check are the same code. `DefaultDestinationGuard` refuses ranges that contain every subnet of `IpUtils::PRIVATE_SUBNETS`, so it refuses at least what Symfony's class refuses. |
| There is no allow list of internal destinations. | Symfony's `$allowList` argument exists only from 8.1, and the default stack does not use `NoPrivateNetworkHttpClient`. A plugin that needs to reach an internal host uses a host guard that allows it, or builds that one client with `allowPrivateNetwork: true` on `HttpClientFactory::create()`. |
| With a proxy, the checked address is still pinned; a guard that returns no address for a proxied host is accepted only with a proxy that resolves the destination itself; a numeric proxy host that is not a canonical IP literal is refused. Symfony applies no guard to the proxy. | The pin is unused when the proxy resolves, and it holds the checked address when the transport connects directly because it reads a `no_proxy` entry (CIDR, `host:port`, the environment variable) differently from this class, or resolves for `socks4://` and `socks5://`. A decimal, octal or hex proxy host is an address the guard would read as a name. |
| A redirect from HTTPS to HTTP is refused, on any hop and to the same host too. Symfony follows it. | Over HTTP the body and every header that is not `Authorization` or `Cookie` (an API key, an HMAC signature) travel in clear text, and Symfony protects only those two. There is no option to allow it: a client that needs HTTP calls the HTTP URL itself. |
| A proxy on a private address is accepted; a proxy at a link-local, metadata, multicast or unspecified address is refused. | The proxy is operator configuration, never user input. With a proxy, the guard still checks the destination of every hop and accepts on connect only the proxy's own address. A proxy given as a canonical IP literal goes through `resolveProxy()` before any request. A proxy given by name, a literal with a trailing dot (`169.254.169.254.`) included, is resolved through `resolveProxy()` once per request, on the first hop that uses the proxy and before the request is handed to the inner client; the inner client gets the first address the guard accepted in place of the name, with the scheme, credentials and port kept, and later hops reuse that pin. Pinning the first address gives up the transport's failover to the other A or AAAA records of the proxy name. A guard that does not implement `ProxyResolvingDestinationGuardInterface` has a proxy name refused before any request. Resolving on connect instead would let the transport resolve the name on its own: a name rebound between the check and the connection would receive the request and its `Proxy-Authorization` once before the refusal. An `https://` proxy keeps its name, because its certificate is verified against that name, and a rebound address fails the TLS handshake before any request byte. That holds only while the proxy certificate is verified and no internal host shares it: with `verify_peer` off, `NativeHttpClient` also stops verifying the proxy, and its `primary_ip` is empty behind a proxy, so no connected-address check runs either. Give an `https://` proxy with verification on, or as an IP address. `no_proxy` is read as curl reads it: `*` bypasses the proxy only as the whole list. |
| The private-network opt-out is an argument of `HttpClientFactory::create()` and has no composition option. | A guard that a configuration value can turn off is a guard that a copied configuration turns off. The opt-out sits at the call that builds one client. |
| Host mail transports refuse CR/LF in the subject and header values, which Symfony encodes. | The host function receives the subject as a plain string and Symfony's encoding is not applied on that path. |
| `verifyFresh()` and the event-id recipe are best effort. | The freshness check is a guard against mistakes and replay, and a cache entry is not a lock. The guarantee for exactly-once handling is a unique key in the component's database. |
| Host mail transports refuse what the host cannot do (Moodle: Cc/Bcc, more than one attachment, attachments outside dataroot or tempdir, `cid` images). | Moodle's `email_to_user()` takes user objects and has those limits. A silent drop of a recipient or attachment is worse than a thrown `TransportException`. |
| Host cache adapters extend `AbstractAdapter`, whose abstract methods live in an `@internal` trait. | `doFetch`, `doHave`, `doClear`, `doDelete` and `doSave` are the only way Symfony and third parties write a backend. The conformance test runs against both vendor lines, so a change shows up in CI. |
| The Moodle cache area can expire entries sooner than the item TTL. | The admin sets the MUC area's expiry. The adapter documents it as its one exception. |
| The WordPress HTTP client does not fire `pre_http_request`, `http_request_args` or `http_response`. | The client is Symfony's, not `WP_Http`. A client built on `WP_Http` would keep those filters but lose streaming and concurrency, and would hide the guard and the `resolve` pin behind a host API. That option was evaluated and discarded. Tests use `MockHttpClient`. |

## Revisit at the next MAJOR

On 2026-12-11 the leadership decided that the console, the scheduler and the rate limiter stay in the framework (FW-025, FW-008). How a host or an application switches those features off was left open. On 2026-12-13 the leadership decided that nothing changes before the 2.0.0 cut.

Measured on 2026-12-11: the full `vendor/` is 24.4 MB; without the 11 infrastructure packages it is 19.0 MB, about 22% less. A feature that is installed and not used costs almost nothing per request. The exception is the rate limiter of the standalone application, which is on by default.

- **After 2.0.0, without a break.** Configuration keys that switch the console, the scheduler and the rate limiter off, added only when there is a real request for them.
- **At the next MAJOR.** Making a required package optional is a break, so it waits for the next MAJOR: either the rate limiter and the scheduler move to `suggest` and the framework detects them with `class_exists`, or they move to satellite packages. This decision is revisited then.

## Tests that prove it

Every row runs on the 7.4 and 8.1 CI jobs. The kit classes live in `src/` `Conformance` namespaces (FW-024) that host repositories extend, and `tests/Conformance/*DefaultsTest` proves each one on the framework's own implementation.

| Clause | Test | State |
|---|---|---|
| The hasher port is Symfony's interface; the default is Symfony's `NativePasswordHasher`; the framework has no hasher type | tests/Security/PasswordHasherBindingTest | coded |
| bcrypt pre-hash: a password over 72 bytes and a password with NUL verify only against themselves, in `hash()` and `verify()` | tests/Security/PasswordHasherParityTest | coded |
| Input over 4096 bytes: `hash()` throws `InvalidPasswordException`, `verify()` is false, a DTO password field gives 422 | tests/Security/PasswordLengthLimitTest (a multibyte password counted in bytes gives 422, not `InvalidPasswordException`) | coded |
| Authenticators call `needsRehash()` after a successful verify | tests/Security/PasswordRehashOnLoginTest (aSuccessfulLoginUpgradesAWeakHash, aFailedLoginNeverRewritesTheStoredHash, aCurrentHashIsLeftAlone) | coded |
| Required packages (including `egulias/email-validator` `^4.0`) are in `composer.json` `require`, the Symfony ones with `^7.4 \|\| ^8.1` | tests/Tooling/RequiredPackagesTest | coded |
| The default mailer is `Mailer` over `null://null` and `send()` does not throw | tests/Mail/StandaloneNullTransportTest | coded |
| A host transport refuses CR/LF in the subject and in header values with `TransportException`, before sending (the Symfony `Email` itself does not throw for a subject) | tests/Mail/MailHeaderInjectionTest | coded |
| A host transport refuses a `RawMessage` that is not an `Email` before sending | tests/Mail/HostTransportRejectsRawMessageTest | coded |
| A host transport refuses an envelope recipient outside `acceptedRecipients()` and sends nothing | tests/Mail/HostTransportRejectsUnsupportedRecipientsTest | coded |
| Mail transport conformance for hosts (refusal rules, no silent drop; events come from `AbstractTransport::send()` and the kit has no dispatcher hook) | `Middag\Framework\Mail\Conformance\MailTransportConformanceTestCase`, run by tests/Conformance/MailTransportDefaultsTest | coded |
| `HttpClientInterface` is the contract and `createPsr18()` derives a `Psr18Client` | tests/Http/Client/HttpClientFactoryContractTest | coded |
| The standalone default blocks private destinations, on the first request and on a redirect hop; with `allowPrivateNetwork: true` it accepts them. Real HTTP, no validator stub | tests/Http/Client/HttpClientSsrfTest | coded |
| A blocked destination and a transport failure throw `TransportExceptionInterface`; 4xx/5xx throws at `getContent()` | tests/Http/Client/FailureRulesAreSymfonyRulesTest | coded |
| `GuardedHttpClient` pins the checked IP through `resolve` on the first request and on every redirect hop (a guard that answers differently the second time does not change the connection) | tests/Http/Client/GuardedHttpClientPinsResolveOnEachHopTest | coded |
| `GuardedHttpClient` drops `Authorization` and `Cookie` on a cross-origin redirect; 303 turns any method into GET (HEAD stays), 301 and 302 turn POST into GET; the body and `Content-Length`, `Content-Type` and `Transfer-Encoding` go; the caller's `max_redirects` is respected | tests/Http/Client/GuardedHttpClientRedirectSemanticsTest | coded |
| With a Moodle proxy active and the host outside `proxybypass`, `pin()` validates the URL only and `assertConnected()` accepts the proxy IP | `HttpClientDecoratorConformanceTestCase` (`proxyActive`), run by tests/Conformance/HttpClientDecoratorDefaultsTest | coded |
| `GuardedHttpClient` calls `assertConnected()` for `primary_ip` | tests/Http/Client/GuardedHttpClientAssertsConnectedIpTest | coded |
| The installed `symfony/http-client` major is in the reviewed list kept next to `GuardedHttpClient` | tests/Http/Client/ReviewedVendorMajorTest | coded |
| Destination guard conformance for hosts (SSRF ranges, `resolve` honoured by the transport, rebinding) | `Middag\Framework\Http\Client\Conformance\HttpClientDecoratorConformanceTestCase`, run by tests/Conformance/HttpClientDecoratorDefaultsTest | coded |
| No retry without a strategy; with `GenericRetryStrategy` defaults, 503 with `Retry-After` is retried, a POST is not retried on 500, 504 or a failure after the connection, and a POST to a host that does not resolve makes `maxRetries + 1` attempts | tests/Http/Client/HttpRetryTest | coded |
| `base_uri` and `max_redirects` of the factory apply at the guard: a relative URL resolves before the check, a private base URI is refused, `max_redirects` 1 stops after one hop and 0 returns the 3xx | tests/Http/Client/HttpClientFactoryOptionsTest | coded |
| A proxy name is resolved by the guard before the request and connected to at the checked address, even when the name is rebound later; a proxy name at a refused address is refused before any connection; the inner client gets the checked address with the scheme, credentials and port kept, IPv6 in brackets, on every hop; an `https://` proxy keeps its name; a name with no address is refused before any request | tests/Http/Client/GuardedHttpClientProxyTest (`aProxyNameIsConnectedToAtTheAddressTheGuardCheckedEvenWhenItIsReboundLater`, `aProxyNameThatResolvesToAnAddressNoProxyCanSitAtIsRefusedBeforeAnyConnection`, `theProxyNameIsResolvedBeforeTheConnectionEvenWhenNoneIsMade`), tests/Http/Client/GuardedHttpClientProxyPinTest | coded |
| A redirect from HTTPS to HTTP is refused, to another host and to the same host, also after an upgrade; the message names only the origins; a 307 to another origin sends the body again without `Authorization` | tests/Http/Client/GuardedHttpClientHopRulesTest (`aRedirectFromHttpsToHttpIsRefused`, `aDowngradeAfterAnUpgradeIsRefusedAtTheSecondHop`, `theRefusalNamesOnlyTheOriginsNeverThePathOrTheQuery`, `aMethodPreservingRedirectToAnotherOriginSendsTheBodyAgainAndDropsTheCredentials`) | coded |
| The connected address of every hop is checked, also when it repeats | tests/Http/Client/GuardedHttpClientHopRulesTest (`theConnectedAddressOfEveryHopIsCheckedEvenWhenItRepeats`) | coded |
| A percent-encoded host is checked, pinned and sent decoded, on the first request and on a redirect; a host that is not a valid name once decoded is refused | tests/Http/Client/GuardedHttpClientHopRulesTest (`aPercentEncodedHostIsCheckedPinnedAndSentDecoded`, `aPercentEncodedRedirectHostIsCheckedDecoded`, `aHostThatIsNotAValidNameOnceDecodedIsRefused`) | coded |
| With a proxy the checked address is pinned for every scheme; a guard that gives no address for a proxied host is refused with `socks4://` and `socks5://` and accepted with a proxy that resolves; an ambiguous numeric proxy host is refused before any request; a proxy literal goes through `resolveProxy()` before any request; the default refuses a link-local, metadata, multicast or unspecified proxy and accepts a private one | tests/Http/Client/GuardedHttpClientHopRulesTest (`withAProxyTheCheckedAddressIsStillPinned`, `aGuardThatGivesNoAddressForAProxiedHostIsAcceptedOnlyWhenTheProxyResolves`, `anAmbiguousNumericProxyHostIsRefusedBeforeAnyRequest`, `aProxyLiteralAtAnAddressNoProxyCanSitAtIsRefusedBeforeAnyRequest`, `aProxyLiteralGoesThroughResolveProxyOfTheGuard`), tests/Http/Client/DefaultDestinationGuardTest (`aProxyAtAnAddressNoProxyCanSitAtIsRefused`) | coded |
| `$secret` of `computeSignature()`, `verify()` and `verifyFresh()` is `#[\SensitiveParameter]` in the interface and the class, and a throw inside `verifyFresh()` does not show the secret in the trace | tests/Security/HmacSensitiveParameterTest | coded |
| `verifyFresh()` refuses a builder whose payload does not change with the timestamp, even when the body contains its digits | tests/Security/HmacVerifyFreshTest (`aBuilderThatIgnoresTheTimestampIsRefusedEvenWhenTheBodyContainsItsDigits`) | coded |
| A retry after a redirect gets only what is left of `max_duration`, whether the request or the client sets it | tests/Http/Client/RetryAfterARedirectTest (`theTimeOfTheRedirectIsNotGivenBackToTheRetry`) | coded |
| With retries on, a refused redirect and a refused connected address are asked once; a network failure after a redirect is still retried | tests/Http/Client/RetryThroughGuardTest (`aRefusedRedirectIsNotAskedAgain`, `aRefusedConnectedAddressIsNotAskedAgain`, `aNetworkFailureAfterARedirectIsRetried`) | coded |
| Every retry attempt passes the guard again; `Retry-After` wins over the strategy delay | tests/Http/Client/RetryThroughGuardTest | coded |
| `cache.app` serves PSR-16 and Contracts `CacheInterface` through the guard; a pool without Contracts support serves them too; `test` binds `ArrayAdapter`, other environments `FilesystemAdapter` | tests/Cache/CacheBindingTest | coded |
| Host cache adapter conformance (TTL per item, clear by `enableVersioning()`, Contracts `get()` callback runs once) | `Middag\Framework\Cache\Conformance\CacheAdapterConformanceTestCase`, run by tests/Conformance/CacheAdapterDefaultsTest | coded |
| A pool that failed is not asked during the pause, counts as empty, and is cleared of what was cleared meanwhile; a full pool begins no pause | tests/Cache/Internal/GuardedPoolTest; tests/Conformance/CacheAdapterOfAServerTest | coded |
| Inside a transaction the pool is neither read nor written, and an entry is cleared after the commit | tests/Cache/Internal/GuardedPoolTest; tests/Runtime/StandaloneTransactionTest; tests/Conformance/CacheAdapterDefaultsTest | coded |
| An adapter built with no area, where an area is required, throws and does not fall back to memory (the `createMisconfigured()` clause of `CacheAdapterConformanceTestCase`) | tests/Conformance/CacheAdapterDefaultsTest | coded |
| The bound translator is the Contracts interface and the Validator uses it | tests/Translation/TranslatorBindingTest | coded |
| The standalone `Translator` loads the Validator catalogues and falls back to `en` | tests/Translation/StandaloneTranslatorTest | coded |
| `CatalogueTranslationProbe` is true for an id the catalogue holds (including an entry whose target equals its source) and false for a missing id | tests/Translation/CatalogueTranslationProbeTest | coded |
| `trans()` with an explicit locale changes the string, and `has()` delegates to the catalogue in the standalone translator | tests/Translation/TranslatorContractTest | coded |
| Host translator conformance (`trans()` with locale, plural by `%count%`, placeholders, `has()`, `getLocale()`) | `Middag\Framework\Translation\Conformance\TranslatorConformanceTestCase`, run by tests/Conformance/TranslatorDefaultsTest | coded |
| `ValidationErrorBag` uses the default text when `has()` is false or the translator has no probe | tests/Http/Validation/ValidationErrorBagFallbackTest | coded |
| `MessageWithDefault` serializes to `key`, `domain`, `params`, `defaultMessage` and works with `TranslatableInterface::trans()` | tests/Translation/MessageWithDefaultTest | coded |
| `ViolationKeyMap` derives a short key and refines Length, Range and Count by error code | tests/Translation/Resolver/ViolationKeyMapTest | coded |
| A host that binds its own `ViolationKeyMap` under the id, as a definition or an alias, changes the keys the validation error bag and the form engine's messages give; the default is private | tests/Kernel/ViolationKeyMapBindingTest | coded |
| `verify()`, `isFresh()`, `computeSignature()` and both encodings behave as specified | tests/Security/HmacSignatureVerifierTest | coded |
| `verifyFresh()` binds the timestamp to the signature: an altered header, a stale timestamp, a future timestamp, and a builder whose payload ignores the timestamp all return false | tests/Security/HmacVerifyFreshTest | coded |
| Stripe and Slack builders verify against published vectors through `verifyFresh()` | tests/Security/HmacProviderVectorsTest | coded |
| The documented event-id recipe (hashed key, explicit expiry, `beta: 0`) runs a handler once per id in sequence, accepts an id with reserved characters, and does not recompute early | tests/Security/WebhookEventIdIdempotencyTest | coded |

## Consumer impact

**middag-io/moodle**

- The guarded client refuses a redirect from HTTPS to HTTP, decodes a percent-encoded host before the guard sees it, and calls `resolveProxy()` for every proxy, an IP literal or a name, before any request; a proxy given by name reaches the inner client as the first address `resolveProxy()` returned (an `https://` proxy keeps its name), so `resolveProxy()` must return the addresses the proxy is reached at, and a name it returns no address for is refused. No signature changes; the adapter's `resolveProxy()` decides which proxy addresses it accepts.
- `MoodleMailTransport` extends `AbstractHostTransport`. `acceptedRecipients()` returns what `email_to_user()` can deliver; `deliver()` throws `TransportException` for Cc/Bcc, more than one attachment, attachments outside dataroot or tempdir, and `cid` images.
- The HTTP client is `GuardedHttpClient` with a Moodle `DestinationGuardInterface`; the Guzzle-shaped adapter and its `null`-on-failure behaviour do not exist. The guard calls `curl_security_helper` and the plugin helpers on every hop, honours `proxybypass`, and returns the IP to pin. With a proxy active for the host, it validates the URL only and accepts the proxy's IP.
- `MoodleMucAdapter` is the cache adapter; there is no hand-written PSR-16 class. It takes `component` and `area`, honours item TTL, and throws when no area is given.
- `MoodleTranslator` implements the Contracts interface and `TranslationProbeInterface`. It calls `get_string_manager()->get_string($id, $component, $a, $locale)` when a locale is passed and `get_string()` otherwise. It binds `ViolationKeyMap`. `has()` is `isset(get_string_manager()->load_component_strings($component, $locale)[$id])` with the locale that was passed (`current_language()` when none), because `string_exists()` always looks in the current language (`string_manager_standard.php:278-281`).
- No Moodle hasher is shipped. The hasher is Symfony's.
- The Moodle repository extends the kit tests for transport, guard, cache adapter and translator.

**middag-io/wordpress**

- The guarded client refuses a redirect from HTTPS to HTTP, decodes a percent-encoded host before the guard sees it, and calls `resolveProxy()` for every proxy, an IP literal or a name, before any request; a proxy given by name reaches the inner client as the first address `resolveProxy()` returned (an `https://` proxy keeps its name), so `resolveProxy()` must return the addresses the proxy is reached at, and a name it returns no address for is refused. No signature changes; the adapter's `resolveProxy()` decides which proxy addresses it accepts.
- `WpMailTransport` extends `AbstractHostTransport` over `wp_mail()`.
- The HTTP client is Symfony's with a WordPress guard: `wp_http_validate_url()`, `WP_HTTP_BLOCK_EXTERNAL`, `WP_ACCESSIBLE_HOSTS`, `cafile` from the WordPress bundle, `https_ssl_verify` honoured, mutual TLS by `local_cert`/`local_pk`/`passphrase`. The docs say the `WP_Http` filters do not fire and point to `MockHttpClient`.
- The cache adapter uses `wp_cache_*` with a persistent object cache and transients without one, clears by `enableVersioning()`, and is tested on both backends.
- `WpTranslator` implements the Contracts interface (`switch_to_locale()` for `$locale`) and `TranslationProbeInterface`, and binds `ViolationKeyMap`.
- The component composition (FW-025 and FW-022) binds these services before the framework defaults.

**Demo**

- Uses the standalone defaults: Symfony hasher, `null://null` mail, `GuardedHttpClient`, `FilesystemAdapter`, Symfony `Translator` with the Validator catalogues. The login and install commands call the Symfony hasher with `verify($hashedPassword, $plainPassword)` and `needsRehash()`. The `domain/` code type-hints Symfony contracts only, so it runs unchanged in the three targets.
- A webhook endpoint example shows `verifyFresh()` with a Stripe-style builder and the event-id recipe for a provider without a timestamp.

**Boilerplates**

- The Moodle boilerplate ships `db/caches.php` with the area that `MoodleMucAdapter` uses, and binds the Moodle transport, guard, cache adapter and translator.
- The WordPress boilerplate binds the WordPress transport, guard, cache adapter and translator.
- Both list the new Composer requirements and keep the Symfony names in their examples; neither declares a mailer, hasher, HTTP, cache or translation interface of its own.
