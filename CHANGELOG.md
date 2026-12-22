# CHANGELOG

## 1.0.2 (unreleased)

It requires `matecat/jagua` 4.0.2 or later.

### Features

- A route may name its handler with the class alone: `$router->get('/users/[i:id]', ShowUser::class)` means the same as
  `[ShowUser::class, 'handle']`, which still works. The route cache stays warm with both forms.

## 1.0.1 (2026-12-22)

### Bug fixes

- With `matecat/jagua` 4.0.1, every `JaguaRequestHandler::handle()` call threw `Error: Undefined constant
  Matecat\Jagua\Routes\RouteCacheState::ReplayClosures`. Jagua 4.0 renamed the route cache states `ReplayClosures`
  and `ReplaySetup` to `CacheWithClosures` and `CacheWithSetup`; the request handler now uses the new names.

## 1.0.0 (2026-12-21)

First release. It requires PHP 8.3 or later and `matecat/jagua` 4.x.

### Features

- `JaguaRequestHandler` is a PSR-15 `RequestHandlerInterface` over a Jagua `Router`. It finds the route of a PSR-7
  request with `Router::match()` and returns the response of the `RequestHandlerInterface` class the route names as
  `[Handler::class, 'handle']`.
- Each named route param becomes a request attribute, with the values Jagua's own dispatch gives: `/users/[i:id]` and
  `/users/7` give the attribute `id` = `'7'`.
- The request handler builds the answers no route gives with the PSR-17 response factory: 404 when no route matches
  the path, 405 with an `Allow` header when none matches the method, 200 with the same `Allow` header for an
  `OPTIONS` request with no `OPTIONS` route, and 400 for a path with a NUL byte.
- An optional PSR-11 container builds the handler classes. A class the container lacks is built with `new`.
- `RouterConfigurationException` reports a route file or a container setup the request handler cannot serve: a
  route cache that runs the route file on every request, a Jagua middleware route, a route that names no handler
  class, a class `new` cannot build, or a container entry that is not a request handler.
