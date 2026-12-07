# Coming from Laravel

The framework is built on Symfony components and borrows Laravel's API where Laravel's shape helps a plugin or application developer. This page states the rule that governs every borrowed name and lists, API by API, where the framework differs.

## The rule

1. **Inertia follows the protocol to the letter.** The server side of Inertia (FW-006) implements the published Inertia protocol: the page object, `X-Inertia`, `X-Inertia-Version` and the 409 on a version mismatch, partial reloads, `Vary: X-Inertia`, and the 303 after a `PUT`, `PATCH` or `DELETE` redirect. A deviation from the protocol is a bug, not a design choice.
2. **A Laravel name means Laravel behaviour.** A class, method or property that carries a Laravel name behaves as Laravel's does, call by call. When the framework cannot or will not do so, the difference is written on this page, in the section of that API. A difference that is not on this page is a bug.
3. **Static state stays on a closed list.** Laravel's facades and Eloquent models keep process-wide state. Here the static points are a closed list in FW-016 (the Inertia adapter and manager, the Model connection resolver and event dispatcher, the facade slot and a few others), each with the seams that reset it. `tests/Architecture/StaticSurfaceListTest` fails the build when `src/` declares mutable static state outside the list, and a fixture that declares one proves the scan catches it.

## Facades

`Middag\Framework\Kernel\Facade\AbstractFacade` follows `Illuminate\Support\Facades\Facade`: a facade declares `getFacadeAccessor()`, static calls go to the resolved service, the resolved instance is cached unless the facade sets `protected static bool $cached = false`, and `swap()`, `clearResolvedInstance()` and `clearResolvedInstances()` keep their Laravel meaning.

Differences:

- **No test doubles on the facade.** There is no `shouldReceive()`, `spy()`, `partialMock()` or `fake()`, because the framework does not depend on Mockery. A test builds its double and passes it to `swap()`.
- **`swap()` reaches the container too.** As in Laravel, every later resolution of the accessor returns the swapped instance, an access by id and an injection into a service built after the swap included. The framework does it with a decorator on the accessor, because a compiled Symfony container refuses `set()` on a service that is not synthetic. An object built before the swap keeps what it received.
- **One slot per plugin.** The container and the instance cache are kept per facade slot. A plugin with its own kernel declares its own facade base, so two plugins in one process never resolve a facade from each other's container. Laravel has one application per process and one facade root.
- **A method the service does not expose** goes to the service's `__call()` when it has one; otherwise the call throws `BadMethodCallException`, never a visibility error.

## Form requests

`Middag\Framework\Http\Request\AbstractFormRequest` is shaped after `Illuminate\Foundation\Http\FormRequest`: a subclass declares `rules()`, the request is validated before the action runs, and `validated()` returns only the declared fields. The input is the query string and the body merged, trimmed and with empty strings turned into `null`, as Laravel's `TrimStrings` and `ConvertEmptyStringsToNull` middleware do, for this input only.

Differences:

- **Rules are Symfony constraints**, not Laravel rule strings.
- **No `authorize()`.** Authorization is `#[Auth]` on the action (FW-020), checked before any argument is resolved.
- **A failure is a 422 or an Inertia redirect.** A JSON or plain request gets the 422 body with a `field => messages` map; an Inertia request gets the errors flashed and a 303 back. There is no `$redirect`, `$redirectRoute` or `$errorBag` property; the error bag comes from the `X-Inertia-Error-Bag` header.
- **Uploaded files are not input** and never reach `validated()`. Use `#[MapUploadedFile]` or `$request->files`.
- **No type coercion.** A form body carries only strings, so `Type('integer')` fails on a posted `age=30`; use a constraint that accepts the form string and the typed JSON value.

## `validated()`

`validated()` follows Laravel: it returns the declared fields present in the input and nothing else, so an undeclared field never reaches a model through mass assignment. One difference: a field declared with a nested `Assert\Collection` is filtered to the keys of that collection too, where Laravel returns a nested array as it came unless each nested key has its own rule.

## Flash with redirect

Laravel chains the flash onto the redirect: `return back()->with('status', 'Saved.')`. The framework keeps Symfony's model: the controller flashes, then returns the redirect.

```php
$this->flash('success', 'Saved.');

return $this->redirectBack();
```

Differences:

- **No `with()`, `withErrors()` or `withInput()` on the response.** A `RedirectResponse` is Symfony's and carries no session API. `flash()` writes to the flash bag of the request's session and throws when there is none, as Symfony's `addFlash()` does. Validation errors are flashed by the form request on an Inertia request.
- **`redirectBack()` answers 303**, not Laravel's 302, so the Inertia client re-requests the previous page with `GET`.
- **The `Referer` is followed only from the same origin.** A foreign host, a relative or missing `Referer`, or a path that fails the local-path rule goes to the fallback, `/` by default.
- **The flash is a list per level.** `flash()` appends, so two calls for one level give two messages, as Symfony's `FlashBag::add()` does; Laravel's `session()->flash()` replaces the value.

## Model

`Middag\Framework\Persistence\Model` follows Eloquent's semantics where it implements them: mass assignment closed by default (`$guarded = ['*']`, so `fill()` on a model that declares neither `$fillable` nor `$guarded` throws), `$hidden`, `$with`, casts, the model events of `HasEvents` in Laravel's order with `saving` able to cancel, `saveQuietly()`, `withoutEvents()`, observers and the global scopes of `HasGlobalScopes`.

Differences:

- **Timestamps are opt-in.** `$timestamps` defaults to `false` so a table without `created_at` and `updated_at` keeps working; Eloquent defaults it to `true`.
- **The connection comes from a port.** Writes go through `ConnectionAdapterInterface`, so the same model runs on PDO, the Moodle database or `$wpdb`; there is no Laravel connection manager or `DB` facade.
- **The static slot is per plugin.** The connection resolver and the event dispatcher live in a slot that a plugin with its own kernel declares (`OwnsModelSlot`); Eloquent has one per process.
- **An entity is not a model.** A domain entity does not extend `Model` (FW-013); the model is the persistence side.

## Collection

`Middag\Framework\Persistence\Collection` is a subset of `Illuminate\Support\Collection`, plus `find()`, `modelKeys()` and `load()` from the Eloquent collection. A method with a Laravel name behaves as that method does.

Differences:

- **Immutable.** No method changes the collection; every transforming method returns a new instance of the same class. Laravel's `push()`, `put()`, `pull()`, `forget()`, `transform()` and the `ArrayAccess` writes change the receiver, so they are not offered, and `offsetSet()` and `offsetUnset()` throw.
- **A subset.** A Laravel method that is not declared is not there; there are no macros.

## Route middleware

Route middleware is declared with `#[Middleware]` on the controller class or method, or by the route registrar on the route defaults, and it wraps from the broadest scope inward, as Laravel's group middleware wraps the controller's.

Differences:

- **Two phases, not an onion.** A middleware implements `RouteMiddlewareInterface` with `before(Request): ?Response`, run on `kernel.controller` after the access check and before the arguments are resolved, and `after(Request, Response): Response`, run on `kernel.response`. There is no `handle($request, Closure $next)`.
- **The access check runs first.** `#[Auth]` is decided before any route middleware, so a middleware never runs for a request the access check refuses. In Laravel, `auth` is one middleware among the others.
- **An id runs once**, at its outermost position, however many scopes name it, and an excluded id is removed from the whole chain, attribute-declared ids included.
- **A misdeclared middleware fails at route load**, naming the route and the class: an unknown id, a class that is not a route middleware, or a middleware that is not a service.
