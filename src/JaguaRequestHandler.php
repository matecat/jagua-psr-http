<?php
/**
 * Jagua PSR-HTTP - PSR-15 request handler for the Jagua router
 *
 * @link        https://github.com/matecat/jagua-psr-http
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\PsrHttp;

use Matecat\Jagua\Exceptions\HttpException;
use Matecat\Jagua\Exceptions\RoutePathCompilationException;
use Matecat\Jagua\Router;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * Dispatches a PSR-7 request to the RequestHandlerInterface class its Jagua route names
 *
 * Router::match() finds the route; the route names its handler as [Handler::class, 'handle']. The named params of
 * the route become request attributes, as Jagua's dispatch puts them in the named params of its Request, and the
 * handler's response is the answer. The request and the response stay PSR-7: nothing is converted to Jagua's
 * messages.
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
     * @throws HttpException
     * @throws RoutePathCompilationException
     * @throws RuntimeException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // Jagua paths start with "/": a PSR-7 URI with an authority may have an empty path
        $path = $request->getUri()->getPath();
        $result = $this->router->match($path === '' ? '/' : $path, $request->getMethod());

        foreach (array_keys($result->routes) as $ordinal) {
            if (!isset($result->params[$ordinal])) {
                continue;
            }
            /** @var array{class-string<RequestHandlerInterface>, string} $source */
            $source = $this->router->routeSource($ordinal);
            $handler = new $source[0]();

            return $handler->handle(self::withParams($request, $result->params[$ordinal]));
        }

        return $this->responseFactory->createResponse(404);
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
