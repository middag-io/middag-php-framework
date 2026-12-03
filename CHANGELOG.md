# Changelog

## [2.0.0-rc.9](https://github.com/middag-io/middag-php-framework/compare/v2.0.0-rc.8...v2.0.0-rc.9) (2026-12-03)


### Bug Fixes

* **bus:** retry failed messages the way Symfony Messenger does ([164ea77](https://github.com/middag-io/middag-php-framework/commit/164ea7757c97dc770c1185f8076f23346a5d0ff1))
* **database:** validate SQL identifiers before building SQL ([9a2f3c0](https://github.com/middag-io/middag-php-framework/commit/9a2f3c03b3338d0dbd82f080d894df1fd607cb96))
* follow Symfony and Eloquent defaults outside routing, validate SQL identifiers ([e503259](https://github.com/middag-io/middag-php-framework/commit/e503259cab87090d21b4fb74257c68d6b087e5c2))
* **form:** enforce property constraints of #[Field] fields ([b0358d2](https://github.com/middag-io/middag-php-framework/commit/b0358d2c9dfe5dac535c8192d110e2988316a1c2))
* **form:** return only declared fields from validated() ([fa3c328](https://github.com/middag-io/middag-php-framework/commit/fa3c3286d655c28b1de6750c52577abab65767c9))
* **form:** validate #[Field] constraints on the typed value only ([0c2b261](https://github.com/middag-io/middag-php-framework/commit/0c2b26183a775e2ec83721a902ee69f657415df5))
* **form:** validate choice fields against their options ([c2f57bf](https://github.com/middag-io/middag-php-framework/commit/c2f57bf69e7df4d67829696115d8cd24ac8b079b))
* **http:** align the kernel with Symfony's HttpKernel and routing ([69cd95f](https://github.com/middag-io/middag-php-framework/commit/69cd95f42d5414aa5190c122b61d0f3c148c1197))
* **http:** answer 404 for a route value that cannot be coerced ([1b6f547](https://github.com/middag-io/middag-php-framework/commit/1b6f547ec6c7c699025a432e566addc2fb38d5f9))
* **http:** apply #[Cache] only once the call reaches the action ([f1f287e](https://github.com/middag-io/middag-php-framework/commit/f1f287ecca493af6a818f64f5b27dc6eece49f78))
* **http:** finalize responses and answer preflight the way Symfony does ([bc623b7](https://github.com/middag-io/middag-php-framework/commit/bc623b73b5b1434d1e2fae4c27b9ee26f56c4947))
* **http:** invalidate the session on logout ([28f8767](https://github.com/middag-io/middag-php-framework/commit/28f876789dd7998d2a73943bdd568c45abfd0b4c))
* **http:** keep hidden Model attributes out of nested Inertia props ([2b1b1a8](https://github.com/middag-io/middag-php-framework/commit/2b1b1a8947926875764d8f84c3008b3326bfa7c3))
* **http:** keep indexes in validation error keys ([0ca69da](https://github.com/middag-io/middag-php-framework/commit/0ca69da0684861b0b5d591a87d134757c0b673ca))
* **http:** map request and routing errors the way Symfony does ([1cd1a81](https://github.com/middag-io/middag-php-framework/commit/1cd1a81ac06762ea371fb25b687559c7bf9d73a0))
* **http:** map StandaloneKernel errors as HttpKernel does ([0b26fe3](https://github.com/middag-io/middag-php-framework/commit/0b26fe341efbed7fa8328cdbab0e5acf9a56d3e3))
* **http:** match routes the way Symfony's RouterListener does ([13e66b8](https://github.com/middag-io/middag-php-framework/commit/13e66b8aa967fc6ead4b78a122da1154bc538c79))
* **http:** opt in to the loose date parser when hydrating DTOs ([5da92ef](https://github.com/middag-io/middag-php-framework/commit/5da92ef1a5117b80a1242392ab2380e02dc74b90))
* **http:** read session test response headers on PHP 8.3 ([d1808c7](https://github.com/middag-io/middag-php-framework/commit/d1808c7e9a6a37b336912e38e042496801a4251b))
* **http:** resolve class and method #[Cache] in Symfony 8's order ([91b02a0](https://github.com/middag-io/middag-php-framework/commit/91b02a06a7f6e54b0e5b875476d751da7065f739))
* **http:** resolve route closure arguments by name ([dec3d50](https://github.com/middag-io/middag-php-framework/commit/dec3d50be45c14c440b31360b059253a5b87cb61))
* **http:** run route middleware before resolving closure arguments ([bd0e652](https://github.com/middag-io/middag-php-framework/commit/bd0e652894af4208ab5d63c642a5f9d3dfb65ad6))
* **http:** show error debug detail only for 5xx with explicit debug ([da6ae44](https://github.com/middag-io/middag-php-framework/commit/da6ae44c60a9ee30f9265744f8821ca9ea0d5fce))
* **http:** start the native session with safe cookie options ([b3e3f1a](https://github.com/middag-io/middag-php-framework/commit/b3e3f1a678d8f6213ae591bb2f78a122956381f3))
* **http:** wire the serializer the way a Symfony application does ([64c5a9f](https://github.com/middag-io/middag-php-framework/commit/64c5a9f2a7b9ef615c1286dcab197164ade20c45))
* **kernel:** follow Symfony's loader rules in service discovery ([561e215](https://github.com/middag-io/middag-php-framework/commit/561e2158f9796e5d1695f8877e0e581a86c52ea4))
* **kernel:** let #[AsAlias] replace an earlier binding as Symfony does ([988357d](https://github.com/middag-io/middag-php-framework/commit/988357d708fad92c5482ac1db263f0f3b327aa81))
* **mail:** reject commas, angle brackets and control characters in an address ([93198dc](https://github.com/middag-io/middag-php-framework/commit/93198dc277a2d411c10b1929f970193b3df2262d))
* **mail:** strip line breaks from the address display name ([c0aebd7](https://github.com/middag-io/middag-php-framework/commit/c0aebd7d557b969c065653b66716ae284991d809))
* **persistence:** check insert record keys before the connection ([a248c88](https://github.com/middag-io/middag-php-framework/commit/a248c883e6183d52748cb80e71a6308a13220668))
* **persistence:** close Model mass assignment by default and add hidden ([acf9298](https://github.com/middag-io/middag-php-framework/commit/acf929801373a8409249f7e9ec278baab797ad80))
* **persistence:** refuse mass assignment on a totally guarded model ([67cfd48](https://github.com/middag-io/middag-php-framework/commit/67cfd48ff1bb8acf76f7ff1548946ae8bc475b86))
* **persistence:** take aggregates through an explicit raw Expression ([5cfd201](https://github.com/middag-io/middag-php-framework/commit/5cfd2012b90a9181f7c2fade656dd53633c6c32e))


### Consumer impact

**Breaking**
- **CORS preflight:** `OPTIONS` is no longer answered globally with `204` and `Access-Control-Allow-Origin: *`. A CORS preflight is answered only for a route that carries `#[Cors]`, matched by path with the method from `Access-Control-Request-Method`, before authentication. Any other `OPTIONS` request is matched like any method (`405` with `Allow`, or `404`). A route called from another origin must declare `#[Cors]`, and its `headers` must list the non-simple headers the client sends, for example `headers: ['Content-Type']` for JSON. A preflight from a refused origin or for a refused method gets `204` without CORS headers.
- **SQL identifiers:** table, column, alias, select item, join, `where`/`group by`/`having`/`order by` targets and direction, and `insert`/`update`/`upsert` keys are checked against an allowlist (`[A-Za-z_][A-Za-z0-9_]*` per dotted segment, `*`, `table.*`, `[AS] alias`). Anything else throws `InvalidArgumentException` (a `500` through the kernel). Identifiers are validated, not quoted. A sort or filter column that comes from input must be checked by the application against its own list.
- **Raw SQL:** aggregates, functions and reserved words as plain strings (`select('COUNT(*) AS total')`) now throw. Wrap them in the new `Middag\Framework\Persistence\Query\Expression`, which is written verbatim and must never be built from user input.
- **`Model` mass assignment:** `$guarded` defaults to `['*']`. Mass assignment on a model that declares neither `$fillable` nor `$guarded` throws a `LogicException`, as Eloquent does. Declare `$fillable` (or `$guarded = []`). The new `$hidden` keeps attributes out of `toArray()`, `jsonSerialize()` and Inertia props, also inside a DTO or a `paginate()` page.
- **Error debug detail:** debug is on only with an explicit `debug: true`. `null` is off, and `APP_DEBUG`/`MIDDAG_DEBUG` are no longer read. The JSON `debug` block appears only on `5xx`.
- **Mail:** `Address` rejects a comma, `<`, `>`, NUL or any control character in the email, and strips line breaks and control characters from the display name.
- **`#[AsAlias]`:** it replaces any earlier binding of its id, a host binding included, as in Symfony. Automatic interface aliases never replace an existing id. An interface with several discovered implementations gets no alias.
- **Forms:** `validated()` returns only declared fields. Choice fields reject values outside their options. `#[Assert\*]` on a `#[Field]` property is enforced. Nested error keys use dot notation (`items.0.name`).
- **Messenger:** a failed message on a transport without an attempt row (Doctrine, InMemory, Redis) is retried, 3 times with 1000 ms doubled, instead of being dropped. `MultiplierRetryPolicy` with `maxDelay = 0` means no cap.
- **Route closures:** arguments are resolved by parameter name, after the route middleware.

**Behaviour aligned with Symfony**
- **405 and 400:** a `405` carries `Allow`. An invalid Host, malformed JSON or an invalid method override answers `400`, not `500`. Custom exception renderers receive `NotFoundHttpException`/`MethodNotAllowedHttpException`/`BadRequestHttpException`, with the original exception as `getPrevious()`.
- **Response finalization:** `Response::prepare()` runs on every response, so `HEAD` has no body and `204`/`304` have no body. `#[Cors]` and `#[Cache]` headers also reach error responses of their route.
- **Routing:** after a match, `_route`, `_controller` and `_route_params` are on the request. The request context keeps ports and the query string. `GET`/`HEAD` on `/path/` for a route `/path` (or over the wrong declared scheme) answers `301` to the canonical URL.
- **Route values:** an `int`/`float`/`bool` route value that cannot be coerced answers `404` instead of being cast.
- **`#[Cache]`:** headers set by the controller win. `noStore`, `maxStale`, `staleWhileRevalidate` and `staleIfError` apply. `etag`, `lastModified` and `if` throw a `LogicException`. Class and method attributes combine as in Symfony 8: the method's values and `public`/`private` win, and the class's `noStore` wins. On Symfony 7.4 an opposed `noStore` resolves the other way (the method's wins there).
- **Sessions:** `NativeSession` starts with strict mode, cookies only, `HttpOnly`, `SameSite=Lax`, and `Secure` on HTTPS. Logout clears the session and rotates its id.
- **Serialization:** Inertia props and `#[ValidatedDto]` honour the Symfony serializer attributes. Dates, time zones, intervals, Uids and backed enums are normalized and denormalized.
- **`StandaloneKernel`:** maps errors like `HttpKernel`, logs `5xx` and honours `$catch = false`.


### Documentation

* note identifier allowlist limits, session defaults and the retry limit ([ead77e3](https://github.com/middag-io/middag-php-framework/commit/ead77e39dcd5b30e71150925e31aedc7357d20fb))
* show #[Cors] with the headers a JSON client sends ([4721ed4](https://github.com/middag-io/middag-php-framework/commit/4721ed4113c9d0b0fc5c0d7165a7b5694d66ecc3))

## [2.0.0-rc.8](https://github.com/middag-io/middag-php-framework/compare/v2.0.0-rc.7...v2.0.0-rc.8) (2026-12-03)


### Features

* host decides debug and 5xx responses hide exception messages ([832b11b](https://github.com/middag-io/middag-php-framework/commit/832b11b9c9db566951784a07d837828b66885bdb))


### Bug Fixes

* log server errors with a fixed message template ([4baf29b](https://github.com/middag-io/middag-php-framework/commit/4baf29b3002bd37e6d43fbecafd702faba734bf8))

## [2.0.0-rc.7](https://github.com/middag-io/middag-php-framework/compare/v2.0.0-rc.6...v2.0.0-rc.7) (2026-12-03)


### Bug Fixes

* use the default message when the translator echoes the key back ([8d73c75](https://github.com/middag-io/middag-php-framework/commit/8d73c759e52128720e79eb4cc6b1cbb7c264429b))

## [2.0.0-rc.6](https://github.com/middag-io/middag-php-framework/compare/v2.0.0-rc.5...v2.0.0-rc.6) (2026-12-03)


### Features

* carry the duration units, pass every condition operator and use the DateTime case ([8f4fbc9](https://github.com/middag-io/middag-php-framework/commit/8f4fbc9dcbbd5f05005bedee861ba9206a97168d))
* evaluate a matches condition as an ECMAScript-compatible pattern without delimiters ([7039bcc](https://github.com/middag-io/middag-php-framework/commit/7039bccad1d28ef87b2f3c2bf018990887b31a2b))

## [2.0.0-rc.5](https://github.com/middag-io/middag-php-framework/compare/v2.0.0-rc.4...v2.0.0-rc.5) (2026-12-03)


### Documentation

* add UPGRADING.md that starts at 2.0.0 ([65aba0d](https://github.com/middag-io/middag-php-framework/commit/65aba0dde86a213dedcb4c96f0926b8e4e467ad8))
* drop the PHP support sentence the hub does not state ([0fecb08](https://github.com/middag-io/middag-php-framework/commit/0fecb08504fba34df620525eb781eb5e85b0daa7))
* state the support and floor rules in the words of the normative hub pages ([d1be736](https://github.com/middag-io/middag-php-framework/commit/d1be7365461074d62ca3bb96ad04c9e16f9a4737))
* state what TranslatorInterface::has() promises ([1f17ccd](https://github.com/middag-io/middag-php-framework/commit/1f17ccdb38d28380a6386d59f454c5011b0343ca))
* text and governance before 2.0.0 ([d493a0e](https://github.com/middag-io/middag-php-framework/commit/d493a0efbbfe119afa8592b5de85ba9377deaaf6))

## [2.0.0-rc.4](https://github.com/middag-io/middag-php-framework/compare/v2.0.0-rc.3...v2.0.0-rc.4) (2026-12-02)


### Features

* add the AffectedRows capability and state that the capability enum is open ([824d22f](https://github.com/middag-io/middag-php-framework/commit/824d22f54d0629795e7eabd8abedf7991bb7ebef))
* carry the declaration scope of a capability requirement apart from the options it states ([2aad0f2](https://github.com/middag-io/middag-php-framework/commit/2aad0f22419996621806e2ec19d41e37382fde88))
* make the concrete `@api` classes without a subclass final ([d000af3](https://github.com/middag-io/middag-php-framework/commit/d000af317b017d0fcb78d7f360dfe65a899ff582))
* make the route loader final ([ea56924](https://github.com/middag-io/middag-php-framework/commit/ea56924c781357324d4403e6118448a57d9c6583))
* move the CORS middleware and the Flysystem filesystem to the internal surface ([920abeb](https://github.com/middag-io/middag-php-framework/commit/920abebe5e55d7395764c5bcf03148f4127cf310))
* rename the host-free runtime to StandaloneRuntime ([861b774](https://github.com/middag-io/middag-php-framework/commit/861b7747d673bc7b6fb64272dba2f32cba0d9a43))
* resolve a requirement's checked scope in the framework, set the declaration scope only in the join, and count host and definition in its identity ([2980d18](https://github.com/middag-io/middag-php-framework/commit/2980d1881dee09acbfa07bc2675f5424579057cc))


### Documentation

* align the README with the release candidate surface ([d01d6e7](https://github.com/middag-io/middag-php-framework/commit/d01d6e74ef1b88bf6b2e6487b52ebca020c6be1d))
* describe the host context slot, the trusted output opt-out and the fail-closed closure case ([16d07d1](https://github.com/middag-io/middag-php-framework/commit/16d07d136971c24a6f002251a4342f0f7a596b5e))
* keep Debug and Environment out of the extension points, point adapters to scope(), and name who fulfils the failed-module registry ([824fba7](https://github.com/middag-io/middag-php-framework/commit/824fba717354c5eb99b0ba3159f5bbd5c301d840))
* list the ports without an open-source implementation and who fulfils each ([32080da](https://github.com/middag-io/middag-php-framework/commit/32080daa8e80b0864b34e04b5e67f7956119b48a))
* name the adapter releases that refuse #[Auth] outside their base ([d3df96d](https://github.com/middag-io/middag-php-framework/commit/d3df96d90e71478b9ea7f58184ba16905179c029))
* name the standalone runtime in the kernel contract without importing it ([851e5b3](https://github.com/middag-io/middag-php-framework/commit/851e5b32e6604cc7763f18c34d3a92bb8f73756a))
* say the standalone runtime has no compiled container, not no container ([3c7ba6c](https://github.com/middag-io/middag-php-framework/commit/3c7ba6ca7817b8bc9526d495a37815d57efcc2ea))
* state the shared-MAJOR rule and the per-repository window in a few lines and link the policy ([3d79731](https://github.com/middag-io/middag-php-framework/commit/3d79731583609ce9bcea94ec759e93bfb9898cd6))
* state what using, implementing and extending an `@api` type is promised, and that parameter names are part of the contract ([e8d15cb](https://github.com/middag-io/middag-php-framework/commit/e8d15cbe6a767e15e6b2c0a2e82d86b52befd259))

### Consumer impact

- **Declaration scope of capability requirements (breaking for adapters).** A requirement joined from `#[Auth]` carries the scope of the declaration that brought it in `CapabilityRequirement::declarationScope()` (a `DeclarationScope` with `?string $context` and `?int $instanceId`, null where the declaration set none); the join no longer writes `contextlevel` or `instanceid` into `options`. `options` holds only what the requirement states: `CapabilityRequirement::from()` with a definition object no longer merges the definition's options. `CapabilityRequirement::scope(?CapabilityDefinitionInterface $definition = null): ?RequirementScope` resolves the scope to check as one pair (options, then the definition, then the declaration scope, then `system`/`0`) and returns null for mixed sources; adapters deny on null. The join's de-duplication counts the reference host, the definition and the declaration scope. Adapters that read the scope must require `^2.0.0-rc.4`; earlier release candidates get no fix. Design: `docs/decisions/FW-018`.
- `Runtime\StandaloneKernel` is renamed `Runtime\StandaloneRuntime`. `Http\StandaloneKernel` keeps its name.
- `final` on the concrete `@api` classes without a subclass: `QueryBuilder`, `ModelQuery`, `BelongsTo`, `BelongsToMany`, `HasMany`, `HasOne`, `InertiaAdapter`, `InertiaFactory`, `InertiaManager`, `InertiaVersionManager`, `Http\StandaloneKernel`, `Kernel\ContainerFactory`, `Database\Schema\SchemaBuilder`, `Shared\Util\Typing` and `Http\Routing\RouteLoader`. Their protected members become private. `ContainerFactory` drops its unused `logger` constructor parameter.
- `Http\Middleware\CorsMiddleware` and `Filesystem\FlysystemFilesystem` move to `@internal`.
- `Database\Enum\Capability` is an open enum and gains `AffectedRows`. Every `ConnectionAdapterInterface` implementer answers `false` for a case it does not know; the PDO adapter does not report `AffectedRows` yet. The counts of `execute()`, `update()` and `delete()` are meaningful only when it is reported.
- New `@api` types: `Http\Auth\DeclarationScope`, `Http\Auth\RequirementScope`.
- `API-STABILITY.md` states what using, implementing and extending an `@api` type is promised, the named extension points, the second tier of adapter wrappers, that parameter names are part of the contract, the open enum, and the ports without an open-source implementation.
- Known consumers: the Moodle adapter moves to `scope()` and `^2.0.0-rc.4` in its next release candidate; the WordPress adapter reads a definition object's instance id from the definition; the proprietary core and the standalone demo follow the `StandaloneRuntime` rename.

## [2.0.0-rc.3](https://github.com/middag-io/middag-php-framework/compare/v2.0.0-rc.2...v2.0.0-rc.3) (2026-12-01)


### Features

* honor Symfony HTTP exceptions in the kernel ([17e2856](https://github.com/middag-io/middag-php-framework/commit/17e2856c8fd29e5887b5a4cf19b688e4e5553ba7))
* promote the adapter extension points to `@api` ([4ed7ed9](https://github.com/middag-io/middag-php-framework/commit/4ed7ed9f5501d109191577138848071b931703b2))
* promote the Inertia prop contracts to `@api` ([6f482b2](https://github.com/middag-io/middag-php-framework/commit/6f482b2b49e5c20f03d41ae4128ab5d95cdfea1e))


### Bug Fixes

* a class opt-out yields to protected actions, trait aliases match case-insensitively, requirements keep the scope of their declaration ([e3afb5f](https://github.com/middag-io/middag-php-framework/commit/e3afb5fba9b0204e24db622ec34a3bfbc0030503))
* a controller inherits the class-level #[Auth] of its parent classes ([524b40a](https://github.com/middag-io/middag-php-framework/commit/524b40a0156d5d6f1c7c20bc1ac71d712ed4b949))
* escape the message of the HTML error page ([cff4e62](https://github.com/middag-io/middag-php-framework/commit/cff4e62f65164925a8ee585c6435a1ed6827de44))
* gate closures of controller actions answered by __call and refuse closures that cannot be gated ([69282bf](https://github.com/middag-io/middag-php-framework/commit/69282bf8c3ef8fb5ae06e5c1f92b261265f6aac9))
* gate method closures before refusing closure attributes, and treat magic-answered names as named ([b518421](https://github.com/middag-io/middag-php-framework/commit/b518421bcb543109b95a3a929bb35e15e39e8e65))
* join #[Auth] protection over the whole path, honor opt-out only in the concrete class, accumulate #[Middleware], gate invokable controllers ([ae6130a](https://github.com/middag-io/middag-php-framework/commit/ae6130ae4620c6190517b78385295001bd0c5d37))
* keep server-error messages of Symfony HTTP exceptions private ([9fc1395](https://github.com/middag-io/middag-php-framework/commit/9fc13952e0b7d2c2a590e31e6333bb7c9a8ceab2))
* protection inherits and opt-out does not; #[Middleware] accumulates along the ancestry ([298b354](https://github.com/middag-io/middag-php-framework/commit/298b354b6c28b0dad70c113600bd8357c5a326a4))
* read protection from every declaration regardless of trait copies, and route first-class callables of controller actions through the gate ([b70eb5d](https://github.com/middag-io/middag-php-framework/commit/b70eb5d74aa000bc460d54d22fbfcbbebad4d4af))
* resolve #[Auth] and #[Middleware] through overridden methods, traits and parents; refuse them on interfaces; build controllers the container does not hold ([38743b1](https://github.com/middag-io/middag-php-framework/commit/38743b13a1d97df27fe2cd8aff0bef5fe0c78fc1))
* route-style error codes for Symfony HTTP exceptions ([c80c3b6](https://github.com/middag-io/middag-php-framework/commit/c80c3b69ba08a084ced364b52119ae1d7a2033e7))
* updateOrInsert no longer depends on the affected row count ([718ce87](https://github.com/middag-io/middag-php-framework/commit/718ce8791ee29a567117635b930c80038ff8ecbd))


### Documentation

* correct the HostContext multi-component note ([507c374](https://github.com/middag-io/middag-php-framework/commit/507c374b5caf1b37a8b677238c1cf1b02b4d6679))
* describe process-wide state and the adapter conflict rule ([37bd148](https://github.com/middag-io/middag-php-framework/commit/37bd148550159abbc2f47e07601bfa9ec65c35cf))
* fix two docblock typos ([9f44d76](https://github.com/middag-io/middag-php-framework/commit/9f44d7675659cc3521a53adf993667da18fe88f3))
* neutral wording in public comments and examples ([54109a6](https://github.com/middag-io/middag-php-framework/commit/54109a67f93905d12f8cfccd335153943ae03eb4))
* neutral wording in the host event bridge ([0c9d242](https://github.com/middag-io/middag-php-framework/commit/0c9d2425e11eb5f76b33e96dffe474f5a98b3b20))
* scope the Moodle HostContext note to one plugin per site ([b2cfff3](https://github.com/middag-io/middag-php-framework/commit/b2cfff3246fd0ef1747027ba03d5987ef5c6252f))
* state the connection contract semantics ([81382b5](https://github.com/middag-io/middag-php-framework/commit/81382b5dd722030b5db22d7409ef1688506294c4))

### Consumer impact

- `@internal` → `@api` promotions, additive: `Http\HttpKernel` (extension base: the constructor and the protected seams `handleSymfony()`, `applyRouteAuth()` and `applyPlatformAuth()` are contract), `Kernel\Loader\HookfileLoader`, `Http\Contract\RouteLoaderInterface`, `Http\Routing\RouteLoader`, `Form\Field\AbstractField` and the concrete fields returned by `FieldFactory`, `Http\Inertia\InertiaResponse`, `DeferProp`, `MergeProp`, `OptionalProp`, the contracts `DeferrableInterface`, `IgnoreFirstLoadInterface` and `MergeableInterface`, and `MiddagLifecycleViolationException`.
- A controller that throws a Symfony `HttpExceptionInterface` now answers with that exception's status and headers instead of 500. Error codes: `not_found` (404), `method_not_allowed` (405), `http_error` (any other status). Below 500 the client sees the exception message; for 5xx it sees the status text.
- `DefaultExceptionRenderer` HTML-escapes the message of its HTML page and sends `Content-Type: text/html; charset=UTF-8`. An adapter that overrides `renderHtmlPage()` escapes on its own.
- `#[Auth]` protection is the join of every declaration on the controller's path (parent classes, traits including nested ones, overridden or aliased methods): login if any requires it, union of capabilities and requirements, each requirement scoped by the `context` and `instanceId` of its own declaration (options `contextlevel` and `instanceid`). `login: false` applies only in the concrete controller class body (on the class only when no declaration of the action protects it); an opt-out on a base class, in a trait or on an inherited method no longer makes a route public.
- `#[Middleware]` accumulates along the same path: a middleware declared on a base controller, a trait or an overridden parent method now runs for subclasses, once per id.
- `#[Auth]` or `#[Middleware]` on an interface fails with a `LogicException`.
- Invokable controller objects pass the auth gate and `preHandle()`. An `[Fqcn, method]` route whose controller is not in the container is built only when its constructor has no parameters; otherwise it must be registered. A non-controller handler that declares `#[Auth]` is refused.
- `QueryBuilder::updateOrInsert()` returns `true` after updating an existing row, also on hosts that report 0 affected rows. The count returned by `execute()`, `update()`, `delete()` and `upsert()` may be 0 when the host does not report affected rows.
- The connection contracts document their semantics (count or 0, empty delete refused, `MiddagPersistenceException` on failure, nested transactions, named parameters). No signature change; adapters align in their own releases.
- `composer.json` drops the 1.x-era `conflict` on `middag-io/moodle <1.23`.
- Process-wide static state (facade container, Inertia configuration, Model resolvers, host identity) is documented in `API-STABILITY.md`: two consumers in one PHP process need their own scoped copy.
- CI proves Symfony 8.2 on the highest jobs and keeps a job on Symfony 8.1. The declared range is unchanged: `^7.4 || ^8.1`.

## [2.0.0-rc.2](https://github.com/middag-io/middag-php-framework/compare/v2.0.0-rc.1...v2.0.0-rc.2) (2026-11-25)


### Bug Fixes

* **database:** build DBAL schema through the schema editors ([f5666f6](https://github.com/middag-io/middag-php-framework/commit/f5666f60cdd1542c13294ed18b324cb2944ff631))
* **http:** read denormalization errors without the Symfony 8.1 deprecation ([69b6d34](https://github.com/middag-io/middag-php-framework/commit/69b6d3493a9157b082b4e1801f9fc9b002a2bedb))

### Consumer impact

- No public PHP signature change since 2.0.0-rc.1. `DbalSchemaBuilderAdapter` now builds schema through the doctrine/dbal schema editors and `introspectTableByUnquotedName()`, in place of the APIs that dbal 4.5 and 4.6 deprecate. `DtoHydrator` reads `getNotNormalizableValueErrors()` on Symfony 8.1+ and `getErrors()` on Symfony 7.4.
- The emitted DDL and the index names are unchanged. An unnamed index keeps the name DBAL generated for it before, so existing databases see no rename.
- New doctrine/dbal floor: `^4.4.5` (was `^4.1`). Consumers that require doctrine/dbal to use `DbalSchemaBuilderAdapter` must allow `^4.4.5`. Below 4.4.5, SQLite drops the existing indexes of a table altered after it was introspected by unquoted name.
- Table lookups go through `introspectTableByUnquotedName()`, which folds the name the way the platform folds unquoted identifiers. Lower-case table names, the MIDDAG convention, are not affected.
- The version family stays frozen: until 2.0.0 only fixes land, released as `2.0.0-rc.N`.

## [2.0.0-rc.1](https://github.com/middag-io/middag-php-framework/compare/v1.25.1...v2.0.0-rc.1) (2026-11-25)


### Miscellaneous

* cut the first 2.0 release candidate ([4d2cad9](https://github.com/middag-io/middag-php-framework/commit/4d2cad991ec47e1d68162cbf9fb2f6aec5c9562e))

### Consumer impact

- No PHP API change since 1.25.1: `src/` is that of 1.25.1.
- Requires `middag-io/ui ^2.0.0-rc.1`. The ui candidate has no PHP API or wire change since ui 1.15.0. The Moodle and WordPress adapters are suggested at `^2.0`.
- This is a release candidate. Composer installs it only when the root project allows the `rc` stability (for example `minimum-stability: dev` with `prefer-stable: true`) and the constraint names it, such as `^2.0.0-rc.1`. A root that does not allow prereleases stays on 1.x until 2.0.0.
- 2.0.0 is the first supported release, and the cut from the unsupported 1.x line is clean: there is no deprecation cycle. A 1.x consumer applies the consumer impact entries of this changelog up to 1.25.1. The last breaking ones are 1.23.0 (`SchemaBuilderAdapterInterface::indexExistsOnColumns()` added, `IndexIntrospectionInterface` removed) and 1.24.0 (flashed errors are `FormErrors`/`FormErrorBags` value objects, validation errors use the ui `FieldMessage` form).
- Depend only on `@api` types, as `API-STABILITY.md` states, and require `middag-io/framework` with `^2.0` once 2.0.0 is final.
- From this candidate the version family is frozen: until 2.0.0 only fixes land, released as `2.0.0-rc.N`.

## [1.25.1](https://github.com/middag-io/middag-php-framework/compare/v1.25.0...v1.25.1) (2026-11-24)


### Bug Fixes

* **schema:** fit index names to the engine identifier limit ([5c52b84](https://github.com/middag-io/middag-php-framework/commit/5c52b84947b861e36a2667cbf391a7c0529f1da8))
* **schema:** keep a legacy full-name SQLite index instead of duplicating it ([defaa08](https://github.com/middag-io/middag-php-framework/commit/defaa08993fcfb108ec659ab5cc8249ff9d91983))

### Consumer impact

- None; no `@api` change. Index names longer than the engine limit are now shortened the same way on create and drop, and `dropIndex` still finds indexes stored under their old names.


## [1.25.0](https://github.com/middag-io/middag-php-framework/compare/v1.24.1...v1.25.0) (2026-11-24)


### Features

* support PHP 8.6 ([fe6963b](https://github.com/middag-io/middag-php-framework/commit/fe6963b6464ff89f73bbacfc5eeca7ff2989ead4))

### Consumer impact

None; PHP 8.6 is now tested.

## [1.24.1](https://github.com/middag-io/middag-php-framework/compare/v1.24.0...v1.24.1) (2026-11-23)


### Bug Fixes

* give addIndex() the table-qualified index name createTable() uses ([6f31acb](https://github.com/middag-io/middag-php-framework/commit/6f31acbc50184634596245112c9f5612f18c02be))
* name an unnamed index in addIndex() the way createTable() does ([dc9426b](https://github.com/middag-io/middag-php-framework/commit/dc9426b9a6aa234151fddc4a8a7db2076e4a218e))

### Consumer impact

- No signature change. On `DbalSchemaBuilderAdapter`, an index added by `addIndex()` is now named `<table>_<name>`, like one created by `createTable()`, and an unnamed index gets the name DBAL generates in `createTable()` (before, it failed with a syntax error). `MigrationRunner` finds existing indexes by column set, so upgraded tables do not get a duplicate index.
- `dropIndex()` on the DBAL and SQLite adapters accepts the short name and resolves it to the table-qualified one, falling back to the short name for indexes added before this release. The SQLite adapter only drops an index that belongs to the given table.

## [1.24.0](https://github.com/middag-io/middag-php-framework/compare/v1.23.0...v1.24.0) (2026-11-23)


### Features

* adopt ui 1.14 error contracts ([032b875](https://github.com/middag-io/middag-php-framework/commit/032b87598f99a3bb51f3a29401a280512c2ae59e))

### Consumer impact

- Requires `middag-io/ui ^1.14`. `composer.json` declares `"conflict": {"middag-io/moodle": "<1.23"}`: older Moodle adapters read flashed errors as a raw array.
- `FlashBag::setErrors(FormErrors $errors, ?string $bag = null)` is the single writer, and `FlashBag::pullErrors(): FormErrors|FormErrorBags` the single reader (a bag name from `X-Inertia-Error-Bag` yields `FormErrorBags`). Code that passed or read plain arrays must use the value objects.
- Validation errors are no longer flattened to strings. `FormValidator` and `ValidationErrorSerializer::formErrors()` emit ui `FieldMessage` entries (`{message, key, domain, params?}`), and the 422 JSON body uses the same shape, with `params` omitted when empty. Clients must accept the object form of a `FieldError`.
- An empty error map is flashed and shared as `{}`.
- PHPDoc of `AbstractForm::errors()` and `FormValidatorInterface::validate()` widens to the ui 1.14 `FieldError`.

## [1.23.0](https://github.com/middag-io/middag-php-framework/compare/v1.22.0...v1.23.0) (2026-11-23)


### Features

* require index introspection on every schema builder adapter ([e17378a](https://github.com/middag-io/middag-php-framework/commit/e17378a9afbe86d7cd64d685cd4412ccece611fe))


### Bug Fixes

* add missing descriptor indexes to existing tables on upgrade ([bf3e2fb](https://github.com/middag-io/middag-php-framework/commit/bf3e2fb46c0838d055a3e8ac8333c3a7f81dcc69))
* keep empty objects as JSON objects in Inertia props ([ee17d0c](https://github.com/middag-io/middag-php-framework/commit/ee17d0cb95ef98f47a35613672bba51db6cf1d47))
* scope MySQL table and column probes to the current schema ([8b74870](https://github.com/middag-io/middag-php-framework/commit/8b74870fd2bd6bc6ca813e523f450b554d047ba5))


### Documentation

* add enum evolution policy to API-STABILITY ([4c57a90](https://github.com/middag-io/middag-php-framework/commit/4c57a90e6948915dd92a96ebde5fcf0e996a908f))

### Consumer impact

- `SchemaBuilderAdapterInterface` gains `indexExistsOnColumns(string $tableName, array $columns): bool`. Custom adapters must implement it: true when the table has an index of any name or uniqueness over exactly the given ordered columns, false for an absent table.
- `IndexIntrospectionInterface` is removed. Type against `SchemaBuilderAdapterInterface`.
- `MigrationRunner::upgrade()` now adds descriptor indexes that are missing on existing tables, on every adapter. It never drops or alters an index.
- `composer.json` declares `"conflict": {"middag-io/moodle": "<1.22"}`. Moodle hosts need `middag-io/moodle` 1.22 or later.
- Inertia props: an empty `stdClass` now encodes as `{}` instead of `[]` (affects `scope`, `errors`, `theme.strings` and other object props).
- MySQL table and column probes are scoped to the current schema, so a same-named table in another schema no longer counts.

## [1.22.0](https://github.com/middag-io/middag-php-framework/compare/v1.21.1...v1.22.0) (2026-11-23)


### Features

* share typed flash and errors, drop null shared props ([cea5eb9](https://github.com/middag-io/middag-php-framework/commit/cea5eb947d2937176394d036d4824183d2f2a4b1))

### Consumer impact

Requires `middag-io/ui` ^1.13. The shared `flash` prop is built with `FlashMessages::fromArray()`: keys outside `success`, `error`, `info` and `warning`, and non-string values, no longer reach the client through it. The `errors` prop is a `FormErrors`. Empty flash and errors serialize as `{}`. A shared prop that resolves to null is no longer emitted. The `errors` slot does not cover the `X-Inertia-Error-Bag` header.

## [1.21.1](https://github.com/middag-io/middag-php-framework/compare/v1.21.0...v1.21.1) (2026-11-23)


### Documentation

* describe the shared-MAJOR family in the README ([b4de618](https://github.com/middag-io/middag-php-framework/commit/b4de6185d388bed491a28f6bdbda92fe9f60db0d))

### Consumer impact

No consumer impact: documentation-only release.

## [1.21.0](https://github.com/middag-io/middag-php-framework/compare/v1.20.5...v1.21.0) (2026-11-23)


### Features

* **form:** emit form schema value objects from the Inertia renderer ([1241977](https://github.com/middag-io/middag-php-framework/commit/12419775f9f2349bff1b38e081b4620185446ebd))


### Bug Fixes

* **deps:** raise the floor of doctrine/dbal to 4.1 ([456aea0](https://github.com/middag-io/middag-php-framework/commit/456aea0267533afb319111606575c1aae4343fce))


### Documentation

* align SECURITY.md with the uniform library policy ([402c48a](https://github.com/middag-io/middag-php-framework/commit/402c48a49d6742e81cce2d0266379252356722b1))
* apply the version-family support policy ([4a20804](https://github.com/middag-io/middag-php-framework/commit/4a2080426bb9319b7a394fd9df12a7ef89f360ad))
* link the exact adapter repositories in the README ([d0efff9](https://github.com/middag-io/middag-php-framework/commit/d0efff9f93cc06e2686c794897f8fb5525ec5c91))
* state the 3.0 platform floor intent ([f9ff770](https://github.com/middag-io/middag-php-framework/commit/f9ff7709973e46e2075af2395973c99b991fe0fa))
* state the version family rule without internal references ([7140688](https://github.com/middag-io/middag-php-framework/commit/7140688b8eba53123def82d9fb21d0cdeb0d6e02))

### Consumer impact

The Inertia renderer now emits `FormSchemaNodeInterface` value objects for `form_panel` schemas; the serialized payload is unchanged. Requires `middag-io/ui` ^1.11.0. The `doctrine/dbal` floor rises to 4.1.

## [1.20.5](https://github.com/middag-io/middag-php-framework/compare/v1.20.4...v1.20.5) (2026-11-23)


### Documentation

* point the security contact to security@middag.io ([1522e31](https://github.com/middag-io/middag-php-framework/commit/1522e31b105a5932a91673717319998fb22b2363))

### Consumer impact

No consumer impact: documentation-only release.

## [1.20.4](https://github.com/middag-io/middag-php-framework/compare/v1.20.3...v1.20.4) (2026-11-16)


### Bug Fixes

* flash validation errors in the ui FormErrors shape ([5296bcc](https://github.com/middag-io/middag-php-framework/commit/5296bcc79809fc58ef829baced21eb1697deaf7a)), closes [#126](https://github.com/middag-io/middag-php-framework/issues/126)

## [1.20.3](https://github.com/middag-io/middag-php-framework/compare/v1.20.2...v1.20.3) (2026-11-16)


### Bug Fixes

* count decode failures that end an iteration in drain() ([c0daae2](https://github.com/middag-io/middag-php-framework/commit/c0daae2f764822b085eae38f424fcdf4f7f90da0))


### Documentation

* list the whole `@api` surface in API-STABILITY.md ([b80ec3f](https://github.com/middag-io/middag-php-framework/commit/b80ec3f28cd0e22383addb8718a2f102f8f249d3))

## [1.20.2](https://github.com/middag-io/middag-php-framework/compare/v1.20.1...v1.20.2) (2026-11-16)


### Bug Fixes

* **bus:** count a row rejected by get() and fetch once more ([303623f](https://github.com/middag-io/middag-php-framework/commit/303623fc077ae114584ba3fe3a1ae39020d51630))
* **bus:** log decode failures without the queued payload ([ac94999](https://github.com/middag-io/middag-php-framework/commit/ac94999fff232322dd98f6ba58e85520ad71d619))


### Documentation

* add help and status to the README ([25d5c8d](https://github.com/middag-io/middag-php-framework/commit/25d5c8d263f00dca69aaaacd6cd0f799efd07d75))
* link the changelog from the README ([5dbd105](https://github.com/middag-io/middag-php-framework/commit/5dbd105ceb3d17338efac9c979b46da5700034cc))
* point SECURITY and AGENTS at the family support rules ([60dca79](https://github.com/middag-io/middag-php-framework/commit/60dca792fc5e35cf50c1097f8fb46c9238426da1))
* rewrite API-STABILITY.md for the 2.x support policy ([489492e](https://github.com/middag-io/middag-php-framework/commit/489492e62dac8a9ca63edfd304ccf6a2e1adc7ea))

## [1.20.1](https://github.com/middag-io/middag-php-framework/compare/v1.20.0...v1.20.1) (2026-11-16)


### Bug Fixes

* **http:** read a Retry-After HTTP-date as GMT ([90361d0](https://github.com/middag-io/middag-php-framework/commit/90361d0b9e8147512425cc7a0a470935ab176258))

## [1.20.0](https://github.com/middag-io/middag-php-framework/compare/v1.19.0...v1.20.0) (2026-11-16)


### Features

* **bus:** stamp headers carry only the alias key ([e4de3a2](https://github.com/middag-io/middag-php-framework/commit/e4de3a253800609f9e4cd7aa26c7aa70fe6a64c0)), closes [#109](https://github.com/middag-io/middag-php-framework/issues/109)
* **form:** AbstractForm takes the `@api` FormValidatorInterface ([08b5b91](https://github.com/middag-io/middag-php-framework/commit/08b5b91db772573fb3f649362a3d6ff823e6036d))
* **http:** HttpKernelFactory, the supported way to build the HTTP kernel ([375b98c](https://github.com/middag-io/middag-php-framework/commit/375b98cc820708873190385352fbc6c7348fdcfb))


### Bug Fixes

* **bus:** keep the worker alive on every decode-failure shape ([a0c1136](https://github.com/middag-io/middag-php-framework/commit/a0c113626deedc095c2663609178d8baccef0b58)), refs [#108](https://github.com/middag-io/middag-php-framework/issues/108)


### Refactoring

* apply the PHP 8.3 Rector set ([38bdd42](https://github.com/middag-io/middag-php-framework/commit/38bdd4264a2e77e38ba3b213e89cb1ad265caa43))


### Documentation

* point the architecture copies to the hub and refresh the README ([02600f0](https://github.com/middag-io/middag-php-framework/commit/02600f03f4512e889117ea7c9d8d8edf42d940d0))

## [1.19.0](https://github.com/middag-io/middag-php-framework/compare/v1.18.1...v1.19.0) (2026-11-16)


### Features

* **bus:** decode failures are MessageDecodingFailedException ([6f8657e](https://github.com/middag-io/middag-php-framework/commit/6f8657e9f5b682979698058b26896f79a036a455)), closes [#108](https://github.com/middag-io/middag-php-framework/issues/108)
* **bus:** stamp headers keyed by stable alias, dual-written ([5e2e120](https://github.com/middag-io/middag-php-framework/commit/5e2e120ffa6728a982db52abc17e4f3907313271)), closes [#109](https://github.com/middag-io/middag-php-framework/issues/109)
* lote pré-2.0.0 do framework ([#96](https://github.com/middag-io/middag-php-framework/issues/96), [#108](https://github.com/middag-io/middag-php-framework/issues/108), [#109](https://github.com/middag-io/middag-php-framework/issues/109), [#110](https://github.com/middag-io/middag-php-framework/issues/110), [#107](https://github.com/middag-io/middag-php-framework/issues/107)) ([60bb9c5](https://github.com/middag-io/middag-php-framework/commit/60bb9c501fd54135cccf6f89fa9a9cb7c11df41c))
* **shared:** Uuid::visualId() and Uuid::tryVisualId() ([adf5203](https://github.com/middag-io/middag-php-framework/commit/adf5203e17b32dc0602217e118e73d2a52662109)), closes [#107](https://github.com/middag-io/middag-php-framework/issues/107)


### Documentation

* align the versioning policy with the version family (ADR-032) ([53c7e18](https://github.com/middag-io/middag-php-framework/commit/53c7e188a0c78c1c2cf92af183c209fe7113a4e8))
* align the versioning policy with the version family (ADR-032) ([50e7ebb](https://github.com/middag-io/middag-php-framework/commit/50e7ebb9b4d92a977c9b6b51545e73ef9a101422))
* **architecture:** fix drift against the current code and the main branch base ([4634087](https://github.com/middag-io/middag-php-framework/commit/46340877835eda0e0415be5b2cdfbcfe179b54e9))
* **decisions:** correct FW-002/003/007/013/016 and bridge tables against current code ([8c3207c](https://github.com/middag-io/middag-php-framework/commit/8c3207c0e325cb96ba8e73348b480a89207dca53))
* **decisions:** rewrite FW-001..FW-014 as architecture decisions; add FW-015..FW-017 ([cb3c97e](https://github.com/middag-io/middag-php-framework/commit/cb3c97ef5041a93f99b4221cd495631845ab8bd1))
* **decisions:** rewrite FW-001..FW-014 as architecture decisions; add FW-015..FW-017 ([6e9765d](https://github.com/middag-io/middag-php-framework/commit/6e9765d8a9ccb16c69f9247f2efaef454f4c584d))
* drop pre-v2 deadline text ([5af00e8](https://github.com/middag-io/middag-php-framework/commit/5af00e802b405ce649e689d7c6a0cfeea7307831))
* drop pre-v2 deadline text ([75ccea2](https://github.com/middag-io/middag-php-framework/commit/75ccea2b02bf78d6043898c3a10ddf6e9585ca7b))
* tighten the 1.x break rule and the window notes ([b83645c](https://github.com/middag-io/middag-php-framework/commit/b83645c91a6a105fd3fbe71c2de71f2f8b133751))

## [1.18.1](https://github.com/middag-io/middag-php-framework/compare/v1.18.0...v1.18.1) (2026-09-02)


### Bug Fixes

* **inertia:** scope the output-buffer purge to the JSON branch ([#91](https://github.com/middag-io/middag-php-framework/issues/91)) ([945488a](https://github.com/middag-io/middag-php-framework/commit/945488a1bcca78f0d6a1de3ff83fd34a517d6513))

## [1.18.0](https://github.com/middag-io/middag-php-framework/compare/v1.17.0...v1.18.0) (2026-08-28)


### Features

* **runtime:** standalone kernel + `doctrine` transport (core[#164](https://github.com/middag-io/middag-php-framework/issues/164) F6 level 1) ([#89](https://github.com/middag-io/middag-php-framework/issues/89)) ([d5c2785](https://github.com/middag-io/middag-php-framework/commit/d5c27858cdcd8fbb0a17f1e81fc6915c28d43d05))

## [1.17.0](https://github.com/middag-io/middag-php-framework/compare/v1.16.0...v1.17.0) (2026-08-28)


### Features

* **bus:** carry user context across persistent transports ([4b0d0a6](https://github.com/middag-io/middag-php-framework/commit/4b0d0a61ef0c85ade1c9008e10c44ee220ab6191))
* **bus:** carry user context across persistent transports ([56c5c43](https://github.com/middag-io/middag-php-framework/commit/56c5c4364c2469852762ceea55805699396e1464))

## [1.16.0](https://github.com/middag-io/middag-php-framework/compare/v1.15.0...v1.16.0) (2026-08-28)


### Features

* **bus:** rewrite CommandWorker into a production-grade queue worker ([1fa376c](https://github.com/middag-io/middag-php-framework/commit/1fa376cb967fccfc769b47e1fc087f37fc0ede82))
* **bus:** rewrite CommandWorker into a production-grade queue worker ([d8a3078](https://github.com/middag-io/middag-php-framework/commit/d8a307810776d96c4fa24277305264a2d9a68057))


### Refactoring

* **bus:** name transports by transport, not by lane, in the OSS API ([96ab1e0](https://github.com/middag-io/middag-php-framework/commit/96ab1e01c01552e9d1f1078a7cc80485500cdebf))

## [1.15.0](https://github.com/middag-io/middag-php-framework/compare/v1.14.0...v1.15.0) (2026-08-28)


### Features

* **bus:** preserve whitelisted Messenger stamps in CommandSerializer round-trip ([a8f99e7](https://github.com/middag-io/middag-php-framework/commit/a8f99e7afa86d06b8a45951339d0b8dac6d9586b))
* **bus:** preserve whitelisted Messenger stamps in CommandSerializer round-trip ([9c80b9d](https://github.com/middag-io/middag-php-framework/commit/9c80b9df20f8f39304d633c082bf31926e1d9859))

## [1.14.0](https://github.com/middag-io/middag-php-framework/compare/v1.13.1...v1.14.0) (2026-08-27)


### Features

* add shared retry contracts for the outbox/job backends ([6f5c171](https://github.com/middag-io/middag-php-framework/commit/6f5c1712ce3de449bb006c6543d34be7a4e94569))
* add shared retry contracts for the outbox/job backends (core[#164](https://github.com/middag-io/middag-php-framework/issues/164) F1) ([330aaa2](https://github.com/middag-io/middag-php-framework/commit/330aaa207552a4e11440a6c8cf993b0df9dbcff3))


### Bug Fixes

* **ci:** replace removed PHPUnitSetList::PHPUNIT_120 with composer-based set ([a24da86](https://github.com/middag-io/middag-php-framework/commit/a24da86fd418749a92e8f8398ac6211b764aee87))
* **ci:** replace removed PHPUnitSetList::PHPUNIT_120 with composer-based set ([9a75f3c](https://github.com/middag-io/middag-php-framework/commit/9a75f3c73befef6546f29a9ae1ffcd0728714daa))


### Documentation

* canonical AGENTS.md, CLAUDE.md symlink (ADR-017) ([b89906c](https://github.com/middag-io/middag-php-framework/commit/b89906cbcf9d42dc0e96a2477f075e829a6f7ac6))

## [1.13.1](https://github.com/middag-io/middag-php-framework/compare/v1.13.0...v1.13.1) (2026-07-29)


### Miscellaneous

* **build:** cache do phpstan por repo, em vez do diretorio global da maquina ([a542fa7](https://github.com/middag-io/middag-php-framework/commit/a542fa7d2279dcbfa95796c8b05a5a61ff3b47db))
* promove develop para main ([7ea5baa](https://github.com/middag-io/middag-php-framework/commit/7ea5baa508743e193299968fd26881438592f0cc))

## [1.13.0](https://github.com/middag-io/middag-php-framework/compare/v1.12.1...v1.13.0) (2026-07-29)


### ⚠ BREAKING CHANGES

* **shared:** tira o caso Raw do enum Operator

### Features

* **shared:** tira o caso Raw do enum Operator ([b5f3179](https://github.com/middag-io/middag-php-framework/commit/b5f317982cbe26b5c5a06b462276bee4375d77a5))

## [1.12.1](https://github.com/middag-io/middag-php-framework/compare/v1.12.0...v1.12.1) (2026-07-27)


### Bug Fixes

* **http:** não responder visita Inertia com JSON puro ([c02dec2](https://github.com/middag-io/middag-php-framework/commit/c02dec28260bde75f7270e33fc021de2c0012aae))
* **http:** não responder visita Inertia com JSON puro ([c0d86e1](https://github.com/middag-io/middag-php-framework/commit/c0d86e1335366a9c4a77a657b0b37a22ff484b76))
* **http:** não responder visita Inertia com JSON puro ([#72](https://github.com/middag-io/middag-php-framework/issues/72)) ([c02dec2](https://github.com/middag-io/middag-php-framework/commit/c02dec28260bde75f7270e33fc021de2c0012aae))

## [1.12.0](https://github.com/middag-io/middag-php-framework/compare/v1.11.0...v1.12.0) (2026-07-25)


### Features

* **http:** execute route-default middleware on both handler paths ([9bb1f58](https://github.com/middag-io/middag-php-framework/commit/9bb1f5862f2f90c1fabae9cd314a1c8253a58d8b)), closes [#68](https://github.com/middag-io/middag-php-framework/issues/68)
* **shared:** add Uuid value object with RFC 4122 parse and v4/v7 minting ([79ca257](https://github.com/middag-io/middag-php-framework/commit/79ca25725cb65aa84fd0e85d904aa50091fbbdb6)), closes [#69](https://github.com/middag-io/middag-php-framework/issues/69)

## [1.11.0](https://github.com/middag-io/middag-php-framework/compare/v1.10.0...v1.11.0) (2026-07-24)


### Features

* **http:** segregate ControllerInterface into role interfaces (ISP) ([04eebe3](https://github.com/middag-io/middag-php-framework/commit/04eebe3504c322a7ca35cd46ff7de936d5d07549))
* **http:** segregate ControllerInterface into role interfaces (ISP) ([d50c66d](https://github.com/middag-io/middag-php-framework/commit/d50c66d4d2fee11a8cbd328613fb8f764e75cdc9))

## [1.10.0](https://github.com/middag-io/middag-php-framework/compare/v1.9.0...v1.10.0) (2026-07-24)


### Features

* FW batch — portability gate, route auto-discovery, custom casts, webhook primitives ([028520e](https://github.com/middag-io/middag-php-framework/commit/028520ed5dde1ecb14d34dcc234ba91ef650c49b))
* **http:** non-blocking RetryPolicy with Retry-After support ([dfdb8df](https://github.com/middag-io/middag-php-framework/commit/dfdb8df84b75b72ce83b755cdd763d35c34ddbcd))
* **http:** route auto-discovery bridge (opt-in, multi-dir) ([8206d0d](https://github.com/middag-io/middag-php-framework/commit/8206d0d72bde6a183bed1379c31c839ccd4ef7bd))
* **persistence:** custom casts via CastInterface in $casts ([f1b1c2e](https://github.com/middag-io/middag-php-framework/commit/f1b1c2e71a4472c998ecf12e4adbd801b48728e5))
* **portability:** wire deptrac + host-globals scan for FW-011 ([fb3a1c9](https://github.com/middag-io/middag-php-framework/commit/fb3a1c98970472422946a1ace69da0184197c071))
* **security:** HMAC webhook signature verifier ([b3b900a](https://github.com/middag-io/middag-php-framework/commit/b3b900a36c567cce8845cb71643e99e30d6a2e08))


### Documentation

* **events:** specify public hook surface and ratify FW-007 ([a63e486](https://github.com/middag-io/middag-php-framework/commit/a63e486bac9eb64300a56cc5a3dd2b8f483c5635))

## [1.9.0](https://github.com/middag-io/middag-php-framework/compare/v1.8.0...v1.9.0) (2026-07-24)


### ⚠ BREAKING CHANGES

* **database:** SchemaBuilderAdapterInterface::dropIndex() gains a third parameter ($fields); external implementations of the interface must add it to stay signature-compatible.

### Features

* **database:** resolve xmldb index drop by field-set ([d38ddce](https://github.com/middag-io/middag-php-framework/commit/d38ddce8635b3e5deefb34bbe5c18bd51d488c96))


### Documentation

* reformat FW-001..013 to MADR-compact, extract REF to docs-middag-dev ([b0b59c0](https://github.com/middag-io/middag-php-framework/commit/b0b59c00531ab5f762fd7b1af885ecb34ea2146e))

## [1.8.0](https://github.com/middag-io/middag-php-framework/compare/v1.7.2...v1.8.0) (2026-07-16)


### Features

* **database:** add MySQL dialect and host-agnostic query/transaction seams ([0c0b96b](https://github.com/middag-io/middag-php-framework/commit/0c0b96b1ece9441e13069e28d23652bf75c15ebc))
* **shared:** add Typing::toNumber, Inflector and Arr::mergePreferNonNull utils ([7e7cf3e](https://github.com/middag-io/middag-php-framework/commit/7e7cf3ec5b12fbaa06b20af3e14b71136aed21fb))

## [1.7.2](https://github.com/middag-io/middag-php-framework/compare/v1.7.1...v1.7.2) (2026-07-16)


### Miscellaneous

* release 1.7.2 ([6f31c1d](https://github.com/middag-io/middag-php-framework/commit/6f31c1dc11a12bd8b29303721dff6c8fbe53a063))
* sync develop into main for 1.7.2 ([835ae05](https://github.com/middag-io/middag-php-framework/commit/835ae05e16b5cb8d8d7c2619879785c69ed00562))

## [1.7.1](https://github.com/middag-io/middag-php-framework/compare/v1.7.0...v1.7.1) (2026-07-13)


### Documentation

* **kernel:** multi-host warning on HostContext (O5-FW-01) ([48974e2](https://github.com/middag-io/middag-php-framework/commit/48974e2f6355d841f04ca5c6969e0a76c1930f18))


### Miscellaneous

* merge develop (CI PSR-4 guards) into refactor/wp-lib-v2 ([9c81101](https://github.com/middag-io/middag-php-framework/commit/9c811017a36ed3d8b28abc1c8f3a455dd830846d))

## [1.7.0](https://github.com/middag-io/middag-php-framework/compare/v1.6.0...v1.7.0) (2026-07-09)


### Features

* **logging:** add ErrorLogFallbackLogger zero-dep PSR-3 fallback ([b4d9e83](https://github.com/middag-io/middag-php-framework/commit/b4d9e831be9a898143dc1c95d33d85a6e736f6c7))


### Miscellaneous

* promote develop for 1.7.0 release ([ab2fbb3](https://github.com/middag-io/middag-php-framework/commit/ab2fbb30fcd33c1cd25c7606f9dc271a5340b37e))

## [1.6.0](https://github.com/middag-io/middag-php-framework/compare/v1.5.1...v1.6.0) (2026-07-09)


### ⚠ BREAKING CHANGES

* enum case names changed for Capability, DebugMode, Operator and LogLevel. Consumers referencing cases by name must update (backed values unchanged). Requires middag-io/ui with PascalCase cases.
* **http:** remove legacyCapability() from CapabilityRequirement

### Features

* rename all enum cases to strict PascalCase (PER-CS 2.0) ([1d58660](https://github.com/middag-io/middag-php-framework/commit/1d586604e5bd4eefd4347cc971562e6016bfcf4f))


### Refactoring

* **http:** remove legacyCapability() from CapabilityRequirement ([91160f4](https://github.com/middag-io/middag-php-framework/commit/91160f49ed13cd5fefa2b6bb7ba02722d9b2cf21))


### Miscellaneous

* **deps:** drop v prefix from ui constraint ([3114a5b](https://github.com/middag-io/middag-php-framework/commit/3114a5b62af6666c8c15b9762a5f2e653688c58b))
* **deps:** require middag-io/ui ^1.3 ([a451414](https://github.com/middag-io/middag-php-framework/commit/a4514140a45da94f73154ee17ef13bf4642c7cc7))
* release 1.6.0 ([d899e9b](https://github.com/middag-io/middag-php-framework/commit/d899e9b399c1e8aed73eca5f6468b3a8c3bb3b0c))
* release framework 1.6.0 ([090782b](https://github.com/middag-io/middag-php-framework/commit/090782bba628379a1951af08054bd01fffcb35c7))

## [1.5.1](https://github.com/middag-io/middag-php-framework/compare/v1.5.0...v1.5.1) (2026-07-08)


### Miscellaneous

* release 1.5.1 ([fd7836f](https://github.com/middag-io/middag-php-framework/commit/fd7836fa2076fe1c08bd5e1841f41c3132399a2c))

## [1.5.0](https://github.com/middag-io/middag-php-framework/compare/v1.4.0...v1.5.0) (2026-07-08)


### Features

* **persistence:** add relation references ([0e4b705](https://github.com/middag-io/middag-php-framework/commit/0e4b705))

## [1.4.0](https://github.com/middag-io/middag-php-framework/compare/v1.3.0...v1.4.0) (2026-07-08)


### Features

* **database:** typed schema descriptor attributes + reflection reader ([167ff16](https://github.com/middag-io/middag-php-framework/commit/167ff16f3f7263263010769f4d7e58c67d995614))
* **database:** typed schema descriptor attributes + reflection reader ([8b211ff](https://github.com/middag-io/middag-php-framework/commit/8b211ffd0711dbce13beb83ea11ad8beccf64771))

## [1.3.0](https://github.com/middag-io/middag-php-framework/compare/v1.2.1...v1.3.0) (2026-07-07)


### ⚠ BREAKING CHANGES

* **exception:** MiddagLifecycleViolationException is no longer @api.

### Features

* **http:** add PSR-18 HttpClientFactory ([@api](https://github.com/api)) [D-12/LB-2-01] ([3d07074](https://github.com/middag-io/middag-php-framework/commit/3d070740d077abfdefd362e948c13c749d8c0917))
* **http:** forward rich #[Auth] requirements to opt-in controllers [LB-2-04] ([23c0aba](https://github.com/middag-io/middag-php-framework/commit/23c0aba46bd013fd1578d3f3f207745427feb187))
* **http:** rich capability requirements for #[Auth] [N-03/LB-2-03] ([9dbcf9d](https://github.com/middag-io/middag-php-framework/commit/9dbcf9d4b3b15b34565c1e6afe55c43bcbf1d582))


### Refactoring

* **exception:** MiddagLifecycleViolationException [@api](https://github.com/api) -&gt; [@internal](https://github.com/internal) [D-17b/LB-3-03] ([f42339e](https://github.com/middag-io/middag-php-framework/commit/f42339e7e69f129325091095f06e8fe25e8c1355))


### Documentation

* framework CLAUDE.md — drop SortDirection, add DDD/util split note [LB-0-14/LB-0-06] ([84223d4](https://github.com/middag-io/middag-php-framework/commit/84223d4d637fa0e1adbf411b53e3e6140f56a672))


### Miscellaneous

* **dist:** export-ignore /bin in the published archive ([3a78725](https://github.com/middag-io/middag-php-framework/commit/3a78725fa8247f6a886caeffda0d1af74e7ee654))
* release 1.3.0 ([ccaa731](https://github.com/middag-io/middag-php-framework/commit/ccaa7312c9cface31e246c46a999f305885b8514))

## [1.2.1](https://github.com/middag-io/middag-php-framework/compare/v1.2.0...v1.2.1) (2026-07-07)


### Miscellaneous

* **ci:** document the real reusable-workflow limitation ([1410fdc](https://github.com/middag-io/middag-php-framework/commit/1410fdc0d5458b63136665ce682242855f78ded0))
* release 1.2.1 ([531127b](https://github.com/middag-io/middag-php-framework/commit/531127b07c636bc335e050988ff66f54215215af))
* release 1.2.1 ([adc072f](https://github.com/middag-io/middag-php-framework/commit/adc072f58f0c7c30c3198eafa72cb6450dd1c355))
* widen PSR constraints and pin ui to ^v1.2.3 ([246782c](https://github.com/middag-io/middag-php-framework/commit/246782c983fa6f5c4ead74bf73c97c5c7dd9e935))

## [1.2.0](https://github.com/middag-io/middag-php-framework/compare/v1.1.2...v1.2.0) (2026-07-06)


### ⚠ BREAKING CHANGES

* **persistence:** MapperInterface::dbToDomain() now takes array $record (was stdClass) and domainToDb() now returns array (was stdClass). Implementors must update their signatures.

### Features

* **kernel:** add generic FailedModuleRegistryInterface contract ([d3a25a2](https://github.com/middag-io/middag-php-framework/commit/d3a25a2aff1542fa0b3b085b890887bceb31cc73))
* **persistence:** array-native record contract in MapperInterface ([997ba8a](https://github.com/middag-io/middag-php-framework/commit/997ba8a3575b6ee6dbf351ea831bacc74744b21c))


### Bug Fixes

* **schema:** qualify DBAL index names with the table for global uniqueness ([7c26043](https://github.com/middag-io/middag-php-framework/commit/7c2604302617d13f94900ec6118bedbb461331a6))
* **schema:** qualify SQLite index names with the table for global uniqueness ([0149edf](https://github.com/middag-io/middag-php-framework/commit/0149edf0bb3f42f614a5aacf21eef704091f4850))


### Miscellaneous

* release framework 1.2.0 ([c5a1c30](https://github.com/middag-io/middag-php-framework/commit/c5a1c30188ec905cb6be6a643509d6f247c76758))

## [1.1.2](https://github.com/middag-io/middag-php-framework/compare/v1.1.1...v1.1.2) (2026-07-05)


### Miscellaneous

* **deps:** remove unused zircote/swagger-php dev dependency ([a58d194](https://github.com/middag-io/middag-php-framework/commit/a58d1940f12efe554fc199fd321168b834c5bd21))
* release 1.1.2 ([5c4e3b0](https://github.com/middag-io/middag-php-framework/commit/5c4e3b0d64d9739985608c25abe360099d54c8bf))

## [1.1.1](https://github.com/middag-io/middag-php-framework/compare/v1.1.0...v1.1.1) (2026-07-03)


### Miscellaneous

* release 1.1.1 ([a53636b](https://github.com/middag-io/middag-php-framework/commit/a53636bcf1becc9e574c3a6e50f881ccb91fc75f))

## [1.1.0](https://github.com/middag-io/middag-php-framework/compare/v1.0.3...v1.1.0) (2026-07-03)


### Bug Fixes

* **mail:** harden Address validation and quote RFC 5322 display names ([c3b7354](https://github.com/middag-io/middag-php-framework/commit/c3b7354456639feb91152ff415f7554a1466e257))


### Documentation

* **api-stability:** define the 1.x breaking-change policy ([dd26e23](https://github.com/middag-io/middag-php-framework/commit/dd26e237c04c90bc0fc137866c2abb5eb1c84ed0))
* document Observability and Mail concerns ([0996ce1](https://github.com/middag-io/middag-php-framework/commit/0996ce16684b16ae92a975dafb62323f147cae3f))
* drop the last pre-1.0 claims from the security policy and PR template ([b37bf36](https://github.com/middag-io/middag-php-framework/commit/b37bf36a59ae03f3d43370176bf0f280c84c3703))
* **versioning:** gate major releases behind explicit maintainer sign-off ([7594a91](https://github.com/middag-io/middag-php-framework/commit/7594a91cbe570a6f00e640ebd57347581044ceb4))


### Miscellaneous

* **composer:** align coverage scripts with the canonical baseline ([4fc821f](https://github.com/middag-io/middag-php-framework/commit/4fc821f9b1e3fd456c5111c56b6fdb790191ead9))
* **composer:** require symfony/translation-contracts explicitly ([b71d2ce](https://github.com/middag-io/middag-php-framework/commit/b71d2ce2315c9db5426c23176e4d2023cbf8c89a))
* release 1.1.0 ([f022a66](https://github.com/middag-io/middag-php-framework/commit/f022a666caebdafc0f35cd78d34152abfa9e7d27))
* **release:** drop inert pre-major flags from release-please config ([d4ca57b](https://github.com/middag-io/middag-php-framework/commit/d4ca57be6ee7df736c794d4a1d6d2f8b608a6fcd))

## [1.0.3](https://github.com/middag-io/middag-php-framework/compare/v1.0.2...v1.0.3) (2026-07-03)


### Bug Fixes

* **form:** update imports for ui 1.2 namespaces ([2fb9cf4](https://github.com/middag-io/middag-php-framework/commit/2fb9cf4a860e5a27a688ea412057cf1b381caeb7))


### Miscellaneous

* **deps:** require middag-io/ui ^1.2 ([936113d](https://github.com/middag-io/middag-php-framework/commit/936113da2ab25775cf4bd05cc05f744fb46347c7))

## [1.0.2](https://github.com/middag-io/middag-php-framework/compare/v1.0.1...v1.0.2) (2026-07-02)


### ⚠ BREAKING CHANGES

* **mail:** Mail->to/cc/bcc are now list<Address>, from/replyTo ?Address, attachments list<Attachment> (string inputs still accepted and normalised).

### Features

* **filesystem:** flysystem-backed FilesystemInterface adapter ([e3b4691](https://github.com/middag-io/middag-php-framework/commit/e3b46913250a11dc49c4867647f2aa767301157c))
* **mail:** address and attachment value objects with cid embeds ([aaa5f91](https://github.com/middag-io/middag-php-framework/commit/aaa5f91324f4ad0ab1129e9e220acb9dae514ffa))
* **observability:** error reporter port with null and sentry impls ([9ca740a](https://github.com/middag-io/middag-php-framework/commit/9ca740aacdd3fad2bc5b7eabd078d1d1d704384a))


### Documentation

* **changelog:** drop release-please reset noise from 1.0.x sections ([925e341](https://github.com/middag-io/middag-php-framework/commit/925e3415efd577cd70f976e9a5b27fd0b04aa298))


### Miscellaneous

* **composer:** align suggests with shipped code ([e0a044d](https://github.com/middag-io/middag-php-framework/commit/e0a044df0d71d8dacbb3e83073e80bde395d20e4))

## [1.0.1](https://github.com/middag-io/middag-php-framework/compare/v1.0.0...v1.0.1) (2026-06-30)


### Features

* **http:** Inertia v3 server-side bootstrap with configurable app id ([2eaf869](https://github.com/middag-io/middag-php-framework/commit/2eaf86949d27a022473d5c37ecf08f3c613f1e79))


### Miscellaneous

* drop stale Unreleased changelog block, fix host-adapter suggest constraints ([e29d7de](https://github.com/middag-io/middag-php-framework/commit/e29d7defd64d2dd870ec536d17530c1b50407c78))

## [1.0.0](https://github.com/middag-io/middag-php-framework/compare/v0.11.3...v1.0.0) (2026-06-27)


First stable release — promotes the 0.11.x line (concern-first `src/`, PSR-15 HttpKernel with Inertia v3, command bus on symfony/messenger, immutable QueryBuilder, form engine) to the 1.0 API surface. No functional changes over v0.11.3.

## [0.11.3](https://github.com/middag-io/middag-php-framework/compare/v0.11.2...v0.11.3) (2026-06-26)


### Features

* **kernel:** promote core-consumed contracts to [@api](https://github.com/api) surface ([9b57b8d](https://github.com/middag-io/middag-php-framework/commit/9b57b8d56624ad26a2319c57e7307384543862be))


### Documentation

* declare [@api](https://github.com/api) stability policy and freeze core-facing contracts ([924269e](https://github.com/middag-io/middag-php-framework/commit/924269ed7abe53cd825d8a263afc4d720de75567))
* link API-STABILITY from README ([8fc861d](https://github.com/middag-io/middag-php-framework/commit/8fc861da62bb68b98dcce0d5ffe8f190e7771a8d))


### Miscellaneous

* **ci:** update UI dependency resolution note ([402d4a2](https://github.com/middag-io/middag-php-framework/commit/402d4a2cc9071418889756cfa6c11bec8d3a1ee1))
* **ci:** upgrade GitHub Actions ([9831a95](https://github.com/middag-io/middag-php-framework/commit/9831a9519d61898dee1d039fb91043698705bb5e))

## [0.11.2](https://github.com/middag-io/middag-php-framework/compare/v0.11.1...v0.11.2) (2026-06-22)


### Features

* **kernel:** add neutral host component context contract + registry ([ba9e492](https://github.com/middag-io/middag-php-framework/commit/ba9e4923be8e70531d41f5c5920b26430fe2232b))


### Bug Fixes

* **filesystem:** normalize redundant separators in root path ([9f0e674](https://github.com/middag-io/middag-php-framework/commit/9f0e67412073c1674f988dcc79e03722f5aa7398))


### Documentation

* **kernel:** document HostComponentContextInterface bridge contract ([f4e24a2](https://github.com/middag-io/middag-php-framework/commit/f4e24a28c5950da2477fa3f7fdc815becf0a586a))

## [0.11.1](https://github.com/middag-io/middag-php-framework/compare/v0.11.0...v0.11.1) (2026-06-06)


### Features

* **bus:** add attribute-driven command handler resolution ([d8b0518](https://github.com/middag-io/middag-php-framework/commit/d8b05188284f88b60202c6716c2ac6c6f0d57427))


### Refactoring

* **framework:** promote host event bridge seam to public api ([0cdc7d6](https://github.com/middag-io/middag-php-framework/commit/0cdc7d6456bc13290280ec511724e72f36afbc3f))

## [0.11.0](https://github.com/middag-io/middag-php-framework/compare/v0.10.5...v0.11.0) (2026-06-04)


### ⚠ BREAKING CHANGES

* **http:** MiddagValidationException::errors() values and the 422 errors[field] payload change from string|string[] to an object {message,key,domain,params} (a list when a field has several errors).

### Features

* **http:** add ValidationErrorBag (violations to TranslatableMessage map) ([ac77a36](https://github.com/middag-io/middag-php-framework/commit/ac77a367acf36d2a655639ab1007e27e5bbd8cb9))
* **http:** add ValidationErrorSerializer (errors to {message,key,domain,params}) ([be72a04](https://github.com/middag-io/middag-php-framework/commit/be72a04e4d27f13a7a6ec07aa578f285fcbb03bc))
* **http:** resolve validation errors to {message,key,domain,params} on the wire ([29526cf](https://github.com/middag-io/middag-php-framework/commit/29526cf5c410eb115f694eefa0d459e92060c012))
* **translation:** add TranslatableMessage deferred-translation value object ([6012d84](https://github.com/middag-io/middag-php-framework/commit/6012d84c6cb9e74941bee54c7ff4ae55c8bcafbc))
* **translation:** add ViolationKeyMap (constraint violation to short key) ([fff3abc](https://github.com/middag-io/middag-php-framework/commit/fff3abcc5876a55991db5d785bba69d8fc91abdc))
* validation-error i18n contract (deferred-translation) ([cf6dcd0](https://github.com/middag-io/middag-php-framework/commit/cf6dcd0790aa45418c4c3851829ee76126632a66))


### Bug Fixes

* **http:** DtoHydrator routes denormalization errors through the translator ([8fe5d68](https://github.com/middag-io/middag-php-framework/commit/8fe5d68e8f0eccb2de1ed812d49187c3a666efcb))
* **translation:** drop typed class constant so ViolationKeyMap parses on PHP 8.2 ([7066939](https://github.com/middag-io/middag-php-framework/commit/706693929415b7f1e9da06bdcc301a9d1ccf7ad7))


### Refactoring

* **exception:** widen MiddagValidationException errors to TranslatableMessage union ([e301418](https://github.com/middag-io/middag-php-framework/commit/e30141888028ff82ec5f3cfd10b048590d4c517b))
* **http:** AbstractFormRequest emits TranslatableMessage errors, drop in-request translation ([14b7059](https://github.com/middag-io/middag-php-framework/commit/14b70592e41dfcaa7375719c366e82f565f84161))


### Miscellaneous

* ignore docs/superpowers (local agent/brainstorming specs) ([e3a9ea2](https://github.com/middag-io/middag-php-framework/commit/e3a9ea2503f86fbe07349d67956815d65e8a921f))

## [0.10.5](https://github.com/middag-io/middag-php-framework/compare/v0.10.4...v0.10.5) (2026-06-04)


### Bug Fixes

* **http:** coerce blank request input to null (Laravel parity) ([e92465a](https://github.com/middag-io/middag-php-framework/commit/e92465afe638f835e861f08512739144046b0a7b))
* **http:** coerce blank request input to null (Laravel parity) ([d84a33c](https://github.com/middag-io/middag-php-framework/commit/d84a33c204f48a5df18b46719eaf369b363a4fb0))

## [0.10.4](https://github.com/middag-io/middag-php-framework/compare/v0.10.3...v0.10.4) (2026-06-04)


### Features

* **http:** bind typed DTO requests via #[ValidatedDto] ([02cf0ad](https://github.com/middag-io/middag-php-framework/commit/02cf0ad52c6114d8dc0a9cf493df9d78cb4f5e5d))
* **http:** typed DTO request binding via #[ValidatedDto] ([0bbf20f](https://github.com/middag-io/middag-php-framework/commit/0bbf20f239004085585f63865ec76a2ea094d9da))


### Bug Fixes

* **http:** coerce DTO scalars without relying on serializer 8.1 ([15fe2dc](https://github.com/middag-io/middag-php-framework/commit/15fe2dc95ba1937a0352874a5606663a19f7d65f))


### Miscellaneous

* ignore .gstack/ state dir ([44bbc0b](https://github.com/middag-io/middag-php-framework/commit/44bbc0b1c895df8537ebeaf76b11231b7e8a2db7))

## [0.10.3](https://github.com/middag-io/middag-php-framework/compare/v0.10.2...v0.10.3) (2026-06-04)


### Features

* **form:** ship the default EntitySourceRegistry over EntitySourceInterface ([f3d3cf9](https://github.com/middag-io/middag-php-framework/commit/f3d3cf966640f2e4268ac97ba36c3a11412231f5))
* **form:** ship the default EntitySourceRegistry over EntitySourceInterface ([96be563](https://github.com/middag-io/middag-php-framework/commit/96be56386a29d9d24981b5c133a24bd323844107))

## [0.10.2](https://github.com/middag-io/middag-php-framework/compare/v0.10.1...v0.10.2) (2026-06-04)


### Bug Fixes

* **deps:** require the stable middag-io/ui ^1.0 ([12e9118](https://github.com/middag-io/middag-php-framework/commit/12e9118c4eada929cca71f31860427b59f1b4840))
* **deps:** require the stable middag-io/ui ^1.0 ([60ebe39](https://github.com/middag-io/middag-php-framework/commit/60ebe39191f0779610719439f92b5784742351ae))

## [0.10.1](https://github.com/middag-io/middag-php-framework/compare/v0.10.0...v0.10.1) (2026-06-04)


### Bug Fixes

* **deps:** require the reviewed middag-io/ui ^0.9 ([41d077f](https://github.com/middag-io/middag-php-framework/commit/41d077f6b58016fc4e077aa18a72e4a4b36e48ce))
* **deps:** require the reviewed middag-io/ui ^0.9 ([c3f5554](https://github.com/middag-io/middag-php-framework/commit/c3f5554c5cb943f3ce47208653f9c8f641cbfbda))

## 0.10.0 (2026-06-04)

Initial public release.

`middag-io/framework` is the platform-agnostic DDD base for PHP applications:
write your domain against contracts and run it standalone, inside Moodle, or
inside WordPress by swapping the adapter. It wraps Symfony, PSR, Monolog and
Inertia under one coherent API.

See [`docs/architecture.md`](docs/architecture.md) for the technical reference.
