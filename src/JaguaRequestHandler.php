<?php
/**
 * Jagua PSR-HTTP - PSR-15 request handler for the Jagua router
 *
 * @link        https://github.com/matecat/jagua-psr-http
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\PsrHttp;

use InvalidArgumentException;
use Matecat\Jagua\Exceptions\HttpException;
use Matecat\Jagua\Exceptions\RoutePathCompilationException;
use Matecat\Jagua\HttpMethod;
use Matecat\Jagua\Router;
use Matecat\Jagua\Routes\MatchResult;
use Matecat\Jagua\Routes\Route;
use Matecat\Jagua\Routes\RouteCacheState;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionClass;
use ReflectionException;
use RuntimeException;

/**
 * Dispatches a PSR-7 request to the RequestHandlerInterface class its Jagua route names
 *
 * Router::match() finds the route; the route names its handler as Handler::class, or as [Handler::class, 'handle'],
 * which means the same. The named params of the route become request attributes, as Jagua's dispatch puts them in the
 * named params of its Request, and the handler's response is the answer. A PSR-11 container, when given, builds the
 * handlers it has. The request and the response stay PSR-7: nothing is converted to Jagua's messages.
 *
 * It throws RouterConfigurationException for what it cannot serve: a route cache that makes the route file run on
 * every request, matched Jagua middleware, a matched route that names no handler or a class that does not exist, a
 * handler that new cannot build and the container has no entry for, and a container entry for the handler that is
 * not a RequestHandlerInterface.
 *
 * Worth knowing when writing a handler or a route file:
 * - A route param replaces a request attribute of the same name, as withAttribute() does: a value set by a middleware
 *   before the handler is lost. An optional param absent from the URI sets nothing and keeps it.
 * - Params are rawurldecode()d, so a value may hold "/", "..", control characters or bytes that are not UTF-8.
 *   Validate each one where it is used, or restrict it in the route ([i:id], [a:slug]).
 * - Without a route cache, or while the cache records, the route file runs but onError(), onHttpError(),
 *   afterDispatch() and setLazyCallbackFactory() have no effect: nothing reports them. Only the replayed cache
 *   states throw.
 */
final readonly class JaguaRequestHandler implements RequestHandlerInterface
{
    /**
     * @param Router                   $router          The router that holds the routes
     * @param ResponseFactoryInterface $responseFactory Builds the answers no route gives
     * @param ContainerInterface|null  $container       Builds the handlers it has; the others are built directly
     *                                                  with new, so a handler with required constructor arguments
     *                                                  needs an entry in it
     */
    public function __construct(
        private Router $router,
        private ResponseFactoryInterface $responseFactory,
        private ?ContainerInterface $container = null,
    ) {
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException
     * @throws ReflectionException Declared by ReflectionClass; not thrown, is_subclass_of() is checked first
     * @throws RoutePathCompilationException
     * @throws RuntimeException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        self::rejectReplayedRouteFile($this->router->routeCacheState());

        // Jagua paths start with "/": a PSR-7 URI with an authority may have an empty path
        $path = $request->getUri()->getPath();
        try {
            $result = $this->router->match($path === '' ? '/' : $path, $request->getMethod());
        } catch (HttpException $e) {
            // A NUL byte in the path: a 400
            return $this->responseFactory->createResponse($e->getCode());
        }

        self::rejectMiddleware($result);

        // The first route whose path and method both match runs
        foreach ($result->routes as $ordinal => $route) {
            if (isset($result->params[$ordinal])) {
                $handlerClass = self::handlerClass($this->router->routeSource($ordinal), $route);
                $handler = $this->handlerFor($handlerClass);

                return $handler->handle(self::withParams($request, $result->params[$ordinal]));
            }
        }

        return $this->noRouteAnswer($request, $result->routes);
    }

    /**
     * The answer when no route runs: 404 when no route matches the path, else 405 with the Allow methods
     *
     * As Jagua answers it, OPTIONS (compared as sent) with no OPTIONS route gets a 200 that lists the methods.
     *
     * @param array<int, Route> $routes The routes that match the path only, whatever the method
     *
     * @throws InvalidArgumentException
     */
    private function noRouteAnswer(ServerRequestInterface $request, array $routes): ResponseInterface
    {
        $allowed = [];
        foreach ($routes as $route) {
            foreach ((array)$route->method as $method) {
                // Only the keys are read, so storing false is an equivalent mutant.
                // @infection-ignore-all
                $allowed[$method] = true;
            }
        }

        if ($allowed === []) {
            return $this->responseFactory->createResponse(404);
        }

        return $this->responseFactory
            ->createResponse($request->getMethod() === HttpMethod::OPTIONS->value ? 200 : 405)
            ->withHeader('Allow', implode(', ', array_keys($allowed)));
    }

    /**
     * Throws when the route cache makes the route file run on every request
     *
     * Off and Record run it as any app without a cache does, and Warm skips it. CacheWithClosures and CacheWithSetup
     * load the cache and still run the route file, to register its closure routes or its setup calls: the cache saves
     * nothing.
     */
    private static function rejectReplayedRouteFile(RouteCacheState $state): void
    {
        if ($state === RouteCacheState::CacheWithClosures || $state === RouteCacheState::CacheWithSetup) {
            throw new RouterConfigurationException(sprintf(
                'The route cache is in state %s: the route file runs on every request. Remove closure routes and'
                . ' the onError(), onHttpError(), afterDispatch() and setLazyCallbackFactory() calls',
                $state->name,
            ));
        }
    }

    /**
     * Throws when Jagua middleware matches the request: this handler runs no Jagua middleware, so it would be skipped
     */
    private static function rejectMiddleware(MatchResult $result): void
    {
        $ordinal = array_key_first($result->middleware);
        if ($ordinal !== null) {
            throw new RouterConfigurationException(sprintf(
                'Route "%s" is Jagua middleware, which JaguaRequestHandler does not run: use a PSR-15 middleware',
                self::pathOf($result->middleware[$ordinal]),
            ));
        }
    }

    /**
     * The handler: from the container when it has the class, else built with new
     *
     * Only the new branch needs a class that can be built with no arguments: a container may give a handler for an
     * abstract class, an interface or a class with required constructor arguments.
     *
     * @param ReflectionClass<RequestHandlerInterface> $handlerClass The class the route names
     *
     * @throws ContainerExceptionInterface
     */
    private function handlerFor(ReflectionClass $handlerClass): RequestHandlerInterface
    {
        $class = $handlerClass->getName();
        if ($this->container === null || !$this->container->has($class)) {
            // A class with no constructor gives null, which is not > 0
            $required = $handlerClass->getConstructor()?->getNumberOfRequiredParameters();
            if (!$handlerClass->isInstantiable() || $required > 0) {
                throw new RouterConfigurationException(sprintf(
                    '%s cannot be built with new: give the container an entry for it',
                    $class,
                ));
            }

            return new $class();
        }

        $handler = $this->container->get($class);
        if (!$handler instanceof RequestHandlerInterface) {
            throw new RouterConfigurationException(sprintf(
                'The container gave %s for %s, which does not implement %s',
                get_debug_type($handler),
                $class,
                RequestHandlerInterface::class,
            ));
        }

        return $handler;
    }

    /**
     * The Handler class a route registered with Handler::class or [Handler::class, 'handle'] names; throws for any
     * other callback
     *
     * @param string|array{string, string}|null $source The callback of the route, as Router::routeSource() gives it
     * @param Route $route The route, for the message
     *
     * @return ReflectionClass<RequestHandlerInterface>
     * @throws ReflectionException Declared by ReflectionClass; not thrown, is_subclass_of() is checked first
     */
    private static function handlerClass(string|array|null $source, Route $route): ReflectionClass
    {
        // Handler::class alone means [Handler::class, 'handle']; a "Class::method" string names a static method
        $callback = is_string($source) && !str_contains($source, '::') ? [$source, 'handle'] : $source;
        if (is_array($callback)) {
            [$class, $method] = $callback;
            // Only the exact name "handle" is accepted, as the message says, though PHP would call "HANDLE" too
            if ($method === 'handle' && is_subclass_of($class, RequestHandlerInterface::class)) {
                return new ReflectionClass($class);
            }

            if (!class_exists($class) && !interface_exists($class)) {
                throw new RouterConfigurationException(sprintf(
                    'Route "%s" names %s, which does not exist: check the class name and the autoloader',
                    self::pathOf($route),
                    $class,
                ));
            }
        }

        throw new RouterConfigurationException(sprintf(
            'Route "%s" must name Handler::class or [Handler::class, \'handle\'] with Handler implementing %s, not %s',
            self::pathOf($route),
            RequestHandlerInterface::class,
            is_array($source) ? implode('::', $source) : ($source ?? 'a closure or an object'),
        ));
    }

    /**
     * The path of the route as Jagua's own messages print it: the namespace of its with() block, then its path
     */
    private static function pathOf(Route $route): string
    {
        return $route->namespace . $route->originalPath;
    }

    /**
     * Puts the named params of the route into the request attributes, by the rules of Jagua's dispatch: integer keys
     * are skipped, an optional param absent from the URI (null) sets nothing, and each value is rawurldecode()d
     *
     * The rules copy the private Router::mergeRouteParams() of Jagua, so a route gives its handler the same values
     * under both. JaguaRequestHandlerTest runs both dispatches and fails when they part.
     *
     * @param array<int|string, string|null> $params The params the route captured
     */
    private static function withParams(ServerRequestInterface $request, array $params): ServerRequestInterface
    {
        foreach ($params as $name => $value) {
            if (is_string($name) && $value !== null) {
                $request = $request->withAttribute($name, rawurldecode($value));
            }
        }

        return $request;
    }
}
