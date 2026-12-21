# Jagua PSR-HTTP

[![Tests](https://github.com/matecat/jagua-psr-http/actions/workflows/tests.yml/badge.svg?branch=master)](https://github.com/matecat/jagua-psr-http/actions/workflows/tests.yml)
[![License](https://img.shields.io/packagist/l/matecat/jagua-psr-http.svg)](https://packagist.org/packages/matecat/jagua-psr-http)
[![Packagist](https://img.shields.io/packagist/v/matecat/jagua-psr-http.svg)](https://packagist.org/packages/matecat/jagua-psr-http)
[![Installs](https://img.shields.io/packagist/dt/matecat/jagua-psr-http.svg)](https://packagist.org/packages/matecat/jagua-psr-http/stats)
[![Quality Gate Status](https://sonarcloud.io/api/project_badges/measure?project=matecat_jagua-psr-http&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=matecat_jagua-psr-http)
[![Coverage](https://sonarcloud.io/api/project_badges/measure?project=matecat_jagua-psr-http&metric=coverage)](https://sonarcloud.io/summary/new_code?id=matecat_jagua-psr-http)
[![Reliability Rating](https://sonarcloud.io/api/project_badges/measure?project=matecat_jagua-psr-http&metric=reliability_rating)](https://sonarcloud.io/summary/new_code?id=matecat_jagua-psr-http)
[![Maintainability Rating](https://sonarcloud.io/api/project_badges/measure?project=matecat_jagua-psr-http&metric=sqale_rating)](https://sonarcloud.io/summary/new_code?id=matecat_jagua-psr-http)
[![Mutation testing badge](https://img.shields.io/endpoint?style=flat&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fmatecat%2Fjagua-psr-http%2Fmaster)](https://dashboard.stryker-mutator.io/reports/github.com/matecat/jagua-psr-http/master)

`JaguaRequestHandler` lets a PSR-15 application use the [Jagua](https://github.com/matecat/jagua) router. It takes a
PSR-7 request, finds the Jagua route that matches it, and returns the response of the handler class the route names.

The PSR standards it uses:

- PSR-7: the HTTP request and response objects.
- PSR-15: `RequestHandlerInterface`, a class with one method, `handle(ServerRequestInterface): ResponseInterface`.
- PSR-17: factories that build PSR-7 objects. The handler uses one to build the answers no route gives, such as 404.
- PSR-11: a container that builds objects by name. It is optional.

The package brings the router only. The application brings the code that creates the request, the middleware pipe
and the emitter that sends the response.

## Install

```bash
composer require matecat/jagua-psr-http
```

Requirements:

- PHP 8.3 or later.
- `matecat/jagua` with `Router::match()`. Until Jagua 4.0 is tagged, that is the branch `refactor/middleware-first`.
- A PSR-7 and PSR-17 implementation, for example `nyholm/psr7`.

## Usage

1. Write a handler class for each route. It implements `RequestHandlerInterface`.

   ```php
   use Nyholm\Psr7\Response;
   use Psr\Http\Message\ResponseInterface;
   use Psr\Http\Message\ServerRequestInterface;
   use Psr\Http\Server\RequestHandlerInterface;

   final class ShowUser implements RequestHandlerInterface
   {
       public function handle(ServerRequestInterface $request): ResponseInterface
       {
           return new Response(200, [], 'User ' . $request->getAttribute('id'));
       }
   }
   ```

2. Register the route with `[Handler::class, 'handle']`.

   ```php
   use Matecat\Jagua\Router;

   $router = new Router();
   $router->get('/users/[i:id]', [ShowUser::class, 'handle']);
   ```

3. Build the request handler and call it, or put it at the end of a PSR-15 pipe.

   ```php
   use Matecat\Jagua\PsrHttp\JaguaRequestHandler;
   use Nyholm\Psr7\Factory\Psr17Factory;

   $factory = new Psr17Factory();
   $handler = new JaguaRequestHandler($router, $factory);

   $response = $handler->handle($factory->createServerRequest('GET', '/users/7'));
   // 200, body "User 7"
   ```

A route must name its handler as `[Handler::class, 'handle']`, with the method name in lower case. Any other callback
throws `RouterConfigurationException`: a closure, a `'Class::method'` string, another method, or a class that does
not implement `RequestHandlerInterface`.

## Route params

Each named param of the route becomes a request attribute. With the route `/users/[i:id]`, the request `/users/7`
reaches the handler with `$request->getAttribute('id') === '7'`. The values are the ones Jagua's own dispatch gives:

- Each value is decoded with `rawurldecode()`: `a%20b` gives `a b`, `a%2Fb` gives `a/b`, and `a+b` stays `a+b`.
- An optional param that is absent from the URI sets no attribute.
- The numbered groups of a custom regex route (`@^/n/(\d+)$`) set no attribute.

A param replaces a request attribute of the same name. Example: a middleware sets the attribute `id` to `'42'`, and
the route `/users/[i:id]` matches `/users/7`; the handler gets `'7'`.

A decoded value may hold `/`, `..`, control characters or bytes that are not valid UTF-8. Check each value where the
handler uses it, or restrict it in the route: `[i:id]` accepts digits only, `[a:slug]` letters and digits only.

## Answers when no route runs

The request handler builds these answers with the PSR-17 factory. Each one has an empty body.

| Request | Answer |
|---|---|
| No route matches the path | 404 |
| A route matches the path, none matches the method | 405, with an `Allow` header that lists the methods |
| `OPTIONS` on a path with no `OPTIONS` route | 200, with the same `Allow` header |
| The path holds a NUL byte, raw or as `%00` | 400 |

The `Allow` header lists each method once, in the order the routes were registered: `Allow: GET, POST`.

Jagua compares the method as the client sent it. A `HEAD` request runs the `GET` route of its path. The response then
carries the body the handler wrote, so the emitter must drop it, as the HTTP standard asks for `HEAD`. The method
`get` in lower case matches no `GET` route and gets a 405.

## Container

Give a PSR-11 container as the third argument to build handlers that need constructor arguments:

```php
$handler = new JaguaRequestHandler($router, $factory, $container);
```

For each request, the handler asks the container for the class the route names. When `has()` returns `true`, it
calls `get()` and uses that object. When the container lacks the class, or no container is given, the handler
builds the class with `new` and no arguments.

These classes need a container entry, and throw `RouterConfigurationException` without one:

- an abstract class or an interface;
- a class whose constructor has required arguments.

A container entry that does not implement `RequestHandlerInterface` also throws `RouterConfigurationException`. An
exception from the container or from the handler reaches the caller unchanged.

## Route cache

Jagua can store the route table in a PHP file with `Router::useRouteCache()`. See "Route cache" in the Jagua README.
When the cache is warm, `useRouteCache()` returns `true` and the application skips its route file:

```php
$router = new Router();
if (!$router->useRouteCache(__DIR__ . '/var/routes.php')) {
    require __DIR__ . '/routes.php';
}
$handler = new JaguaRequestHandler($router, $factory, $container);
```

A route file with a closure route, or with a call to `onError()`, `onHttpError()`, `afterDispatch()` or
`setLazyCallbackFactory()`, makes the cache run the route file on every request. The request handler then throws
`RouterConfigurationException` on every request, so the route file must hold handler routes only.

Without a route cache, those four calls have no effect on the request handler, and nothing reports them.

## Errors

`RouterConfigurationException` reports a route file or a container setup to fix. The request handler throws it for:

- a route cache that runs the route file on every request;
- a Jagua middleware route that matches the request, such as `respond(null, '*', ...)` or a negated path like
  `'!/admin'`. Use a PSR-15 middleware in the pipe for that work;
- a matched route that does not name `[Handler::class, 'handle']`, or names a class that does not exist;
- a handler class that `new` cannot build and the container lacks;
- a container entry that does not implement `RequestHandlerInterface`.

Its message names routes, classes and the route cache state. Write it to the log and send the client a plain 500.

## Development

```bash
./vendor/bin/phpunit -d memory_limit=-1 --colors=always
./vendor/bin/phpstan analyse --no-progress
```

## License

MIT.
