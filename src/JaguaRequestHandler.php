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
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionClass;
use RuntimeException;

/**
 * Dispatches a PSR-7 request to the RequestHandlerInterface class its Jagua route names
 *
 * Router::match() finds the route; the route names its handler as [Handler::class, 'handle']. The named params of
 * the route become request attributes, as Jagua's dispatch puts them in the named params of its Request, and the
 * handler's response is the answer. The request and the response stay PSR-7: nothing is converted to Jagua's
 * messages.
 *
 * It throws RouterConfigurationException for what it cannot serve: a route cache that makes the route file run on
 * every request, matched Jagua middleware, and a matched route that names no handler.
 */
final readonly class JaguaRequestHandler implements RequestHandlerInterface
{
    /**
     * @param Router                   $router          The router that holds the routes
     * @param ResponseFactoryInterface $responseFactory Builds the answers no route gives
     */
    public function __construct(
        private Router $router,
        private ResponseFactoryInterface $responseFactory,
    ) {
    }

    /**
     * @throws InvalidArgumentException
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

        // The methods of the routes that match the path only, for the Allow header
        $allowed = [];
        foreach ($result->routes as $ordinal => $route) {
            if (isset($result->params[$ordinal])) {
                $handler = self::handlerFrom($this->router->routeSource($ordinal), $route);

                return $handler->handle(self::withParams($request, $result->params[$ordinal]));
            }
            foreach ((array)$route->method as $method) {
                // Only the keys are read, so storing false is an equivalent mutant.
                // @infection-ignore-all
                $allowed[$method] = true;
            }
        }

        if ($allowed === []) {
            return $this->responseFactory->createResponse(404);
        }

        // As Jagua answers it: OPTIONS (compared as sent) with no OPTIONS route gets a 200 that lists the methods
        return $this->responseFactory
            ->createResponse($request->getMethod() === HttpMethod::OPTIONS->value ? 200 : 405)
            ->withHeader('Allow', implode(', ', array_keys($allowed)));
    }

    /**
     * Throws when the route cache makes the route file run on every request
     *
     * Off and Record run it as any app without a cache does, and Warm skips it. The two Replay states load the cache
     * and still run the route file, to register its closure routes or its setup calls: the cache saves nothing.
     */
    private static function rejectReplayedRouteFile(RouteCacheState $state): void
    {
        if ($state === RouteCacheState::ReplayClosures || $state === RouteCacheState::ReplaySetup) {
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
     * Builds the Handler a route registered with [Handler::class, 'handle'] names, and throws for any other callback
     *
     * @param string|array{string, string}|null $source The callback of the route, as Router::routeSource() gives it
     * @param Route                             $route  The route, for the message
     */
    private static function handlerFrom(string|array|null $source, Route $route): RequestHandlerInterface
    {
        if (is_array($source)) {
            [$class, $method] = $source;
            // Only the exact name "handle" is accepted, as the message says, though PHP would call "HANDLE" too.
            // A Handler must be a class that can be built: an abstract class or an interface cannot.
            if (
                $method === 'handle'
                && is_subclass_of($class, RequestHandlerInterface::class)
                && (new ReflectionClass($class))->isInstantiable()
            ) {
                return new $class();
            }
        }

        throw new RouterConfigurationException(sprintf(
            'Route "%s" must name [Handler::class, \'handle\'] with Handler implementing %s, not %s',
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
     * under both. Keep them in step with it: testParamsArePercentDecodedLikeJaguaDispatch pins them here.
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
