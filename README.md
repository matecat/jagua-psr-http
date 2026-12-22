# Jagua PSR-HTTP

**Jagua routes behind a PSR-15 request handler.**

[![Tests][tests-badge]][tests]
[![Coverage][coverage-badge]][sonar]
[![Mutation score][mutation-badge]][mutation]
[![Quality Gate][gate-badge]][sonar]
[![PHP 8.3+][php-badge]][packagist]
[![Packagist][version-badge]][packagist]
[![License][license-badge]][license]

[tests]: https://github.com/matecat/jagua-psr-http/actions/workflows/tests.yml
[tests-badge]: https://github.com/matecat/jagua-psr-http/actions/workflows/tests.yml/badge.svg?branch=master
[sonar]: https://sonarcloud.io/summary/new_code?id=matecat_jagua-psr-http
[coverage-badge]: https://sonarcloud.io/api/project_badges/measure?project=matecat_jagua-psr-http&metric=coverage
[gate-badge]: https://sonarcloud.io/api/project_badges/measure?project=matecat_jagua-psr-http&metric=alert_status
[mutation]: https://dashboard.stryker-mutator.io/reports/github.com/matecat/jagua-psr-http/master
[mutation-badge]: https://img.shields.io/endpoint?style=flat&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fmatecat%2Fjagua-psr-http%2Fmaster
[php-badge]: https://img.shields.io/badge/php-8.3%2B-777BB4?logo=php&logoColor=white
[packagist]: https://packagist.org/packages/matecat/jagua-psr-http
[version-badge]: https://img.shields.io/packagist/v/matecat/jagua-psr-http.svg
[license]: LICENSE.md
[license-badge]: https://img.shields.io/packagist/l/matecat/jagua-psr-http.svg

```php
use Laminas\HttpHandlerRunner\Emitter\SapiEmitter;
use Matecat\Jagua\PsrHttp\JaguaRequestHandler;
use Matecat\Jagua\Router;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;

$router = new Router();
$router->get('/users/[i:id]', ShowUser::class); // ShowUser implements RequestHandlerInterface

$factory = new Psr17Factory();
$request = (new ServerRequestCreator($factory, $factory, $factory, $factory))->fromGlobals();

$handler = new JaguaRequestHandler($router, $factory);
(new SapiEmitter())->emit($handler->handle($request));
```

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
- `matecat/jagua` 4.0.2 or a later 4.x.
- A PSR-7 and PSR-17 implementation, for example `nyholm/psr7`.

The examples below also use `nyholm/psr7-server`, which builds the request from the PHP superglobals, and
`laminas/laminas-httphandlerrunner`, which sends the response to the client. Any other package that does the same
work fits too.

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

2. Register the route with the handler class.

   ```php
   use Matecat\Jagua\Router;

   $router = new Router();
   $router->get('/users/[i:id]', ShowUser::class);
   ```

3. In `index.php`, build the request from the superglobals, pass it to the request handler and send the response.
   The request handler picks the route from the method and the path of the request: a browser that opens
   `/users/7` sends `GET /users/7`, the route `/users/[i:id]` matches, and `ShowUser` answers `User 7`.

   ```php
   use Laminas\HttpHandlerRunner\Emitter\SapiEmitter;
   use Matecat\Jagua\PsrHttp\JaguaRequestHandler;
   use Nyholm\Psr7\Factory\Psr17Factory;
   use Nyholm\Psr7Server\ServerRequestCreator;

   $factory = new Psr17Factory();
   $request = (new ServerRequestCreator($factory, $factory, $factory, $factory))->fromGlobals();

   $handler = new JaguaRequestHandler($router, $factory);
   (new SapiEmitter())->emit($handler->handle($request));
   ```

   In a PSR-15 application, put the request handler at the end of the middleware pipe instead: the pipe passes
   the request on to it.

A test can build the request by hand and check the response:

```php
$response = $handler->handle($factory->createServerRequest('GET', '/users/7'));
// 200, body "User 7"
```

A route names its handler as `Handler::class`. `[Handler::class, 'handle']`, with the method name in lower case, means
the same. Any other callback throws `RouterConfigurationException`: a closure, a static `'Class::method'` string,
another method, or a class that does not implement `RequestHandlerInterface`. Jagua refuses a `'Class::method'` string
for a method that is not static: `InvalidCallableException` when the route is registered.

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
- a matched route that does not name a handler class, or names a class that does not exist;
- a handler class that `new` cannot build and the container lacks;
- a container entry that does not implement `RequestHandlerInterface`.

Its message names routes, classes and the route cache state. Write it to the log and send the client a plain 500.

## Development

```bash
./vendor/bin/phpunit -d memory_limit=-1 --colors=always
./vendor/bin/phpstan analyse --no-progress
```

## License

MIT. See [LICENSE.md](LICENSE.md).
