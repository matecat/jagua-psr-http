<?php
/**
 * Jagua PSR-HTTP - PSR-15 request handler for the Jagua router
 *
 * @link        https://github.com/matecat/jagua-psr-http
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\PsrHttp\Tests;

use InvalidArgumentException;
use LogicException;
use Matecat\Jagua\PsrHttp\JaguaRequestHandler;
use Matecat\Jagua\PsrHttp\RouterConfigurationException;
use Matecat\Jagua\PsrHttp\Tests\Fixtures\AbstractHandler;
use Matecat\Jagua\PsrHttp\Tests\Fixtures\EchoHandler;
use Matecat\Jagua\PsrHttp\Tests\Fixtures\NotAHandler;
use Matecat\Jagua\Router;
use Matecat\Jagua\Routes\RouteCacheState;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * The routes and route caches JaguaRequestHandler cannot serve
 */
#[CoversClass(JaguaRequestHandler::class)]
final class JaguaRequestHandlerConfigurationTest extends TestCase
{
    private string $dir;

    private string $file;

    private Psr17Factory $factory;

    /**
     * @throws InvalidArgumentException
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/jagua-psr-http-' . uniqid(more_entropy: true);
        mkdir($this->dir, 0700);
        $this->file = $this->dir . '/routes.php';
        $this->factory = new Psr17Factory();
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    /**
     * The second request loads the cache file and skips the route file: the handler serves the route from the cache
     *
     * @throws Throwable
     */
    public function testAWarmRouteCacheServesTheRoute(): void
    {
        $first = $this->cachedRouter(self::routeFile(...));
        $this->assertSame(RouteCacheState::Record, $first->routeCacheState());
        $this->assertSame(200, $this->handle($first, '/users/7')->getStatusCode());

        $second = $this->cachedRouter(self::routeFile(...));
        $this->assertSame(RouteCacheState::Warm, $second->routeCacheState());

        $response = $this->handle($second, '/users/7');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(EchoHandler::class, $response->getHeaderLine('X-Handler'));
    }

    /**
     * A cached closure route or a setup call makes the route file run on every request: the handler throws, whatever
     * the route
     *
     * @param callable(Router): void $extra The route file line that makes the cache replay it
     *
     * @throws Throwable
     */
    #[DataProvider('replayedRouteFiles')]
    public function testAReplayedRouteFileThrows(callable $extra, RouteCacheState $state): void
    {
        $routes = static function (Router $router) use ($extra): void {
            self::routeFile($router);
            $extra($router);
        };
        $this->handle($this->cachedRouter($routes), '/users/7');
        $second = $this->cachedRouter($routes);
        $this->assertSame($state, $second->routeCacheState());

        $this->expectException(RouterConfigurationException::class);
        $this->expectExceptionMessage(
            'The route cache is in state ' . $state->name . ': the route file runs on every request. Remove closure'
            . ' routes and the onError(), onHttpError(), afterDispatch() and setLazyCallbackFactory() calls',
        );
        $this->handle($second, '/users/7');
    }

    /**
     * @return array<string, array{callable(Router): void, RouteCacheState}>
     */
    public static function replayedRouteFiles(): array
    {
        return [
            'closure route' => [
                static fn(Router $router) => $router->get('/debug', static fn() => ''),
                RouteCacheState::ReplayClosures,
            ],
            'setup call' => [
                static fn(Router $router) => $router->onError(static fn() => null),
                RouteCacheState::ReplaySetup,
            ],
        ];
    }

    /**
     * Without a route cache, a closure route that does not match is not checked: only the route that runs is
     *
     * @throws Throwable
     */
    public function testAnUnmatchedClosureRouteWithoutCacheIsNotChecked(): void
    {
        $router = new Router();
        self::routeFile($router);
        $router->get('/debug', fn() => '');

        $this->assertSame(200, $this->handle($router, '/users/7')->getStatusCode());
    }

    /**
     * Matched Jagua middleware would be skipped, so the handler throws and names it
     *
     * @throws Throwable
     */
    #[DataProvider('middlewarePaths')]
    public function testMatchedJaguaMiddlewareThrows(string $path): void
    {
        $router = new Router();
        $router->respond(null, $path, [EchoHandler::class, 'handle']);
        self::routeFile($router);

        $this->expectException(RouterConfigurationException::class);
        $this->expectExceptionMessage(
            'Route "' . $path . '" is Jagua middleware, which JaguaRequestHandler does not run: use a PSR-15'
            . ' middleware',
        );
        $this->handle($router, '/users/7');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function middlewarePaths(): array
    {
        return ['catch-all' => ['*'], 'negated' => ['!/admin']];
    }

    /**
     * A route whose callback is not [Handler::class, 'handle'] throws, naming the route and its callback
     *
     * @param callable|array{string, string} $callback
     *
     * @throws Throwable
     */
    #[DataProvider('callbacksThatAreNotHandlers')]
    public function testARouteThatDoesNotNameAHandlerThrows(callable|array $callback, string $named): void
    {
        $router = new Router();
        $router->with('/api', static fn(Router $router) => $router->get('/users/[i:id]', $callback));

        $this->expectException(RouterConfigurationException::class);
        $this->expectExceptionMessage(
            'Route "/api/users/[i:id]" must name [Handler::class, \'handle\'] with Handler implementing '
            . RequestHandlerInterface::class . ', not ' . $named,
        );
        $this->handle($router, '/api/users/7');
    }

    /**
     * @return array<string, array{callable|array{string, string}, string}>
     */
    public static function callbacksThatAreNotHandlers(): array
    {
        return [
            'closure' => [static fn() => '', 'a closure or an object'],
            'static string' => [NotAHandler::class . '::staticShow', NotAHandler::class . '::staticShow'],
            'controller method' => [[NotAHandler::class, 'show'], NotAHandler::class . '::show'],
            'method in another case' => [[EchoHandler::class, 'HANDLE'], EchoHandler::class . '::HANDLE'],
            'class without the interface' => [[NotAHandler::class, 'handle'], NotAHandler::class . '::handle'],
        ];
    }

    /**
     * An abstract handler with no container entry cannot be built with new: the handler throws and says so
     *
     * @throws Throwable
     */
    public function testAnAbstractHandlerWithoutAContainerEntryThrows(): void
    {
        $router = new Router();
        $router->get('/users/[i:id]', [AbstractHandler::class, 'handle']);

        $this->expectException(RouterConfigurationException::class);
        $this->expectExceptionMessage(
            AbstractHandler::class . ' cannot be built with new: give the container an entry for it',
        );
        $this->handle($router, '/users/7');
    }

    /**
     * The route file the tests share: one route to a handler
     *
     * @throws InvalidArgumentException
     */
    private static function routeFile(Router $router): void
    {
        $router->get('/users/[i:id]', [EchoHandler::class, 'handle']);
    }

    /**
     * A Router with the route cache, which runs the route file when the cache does not let it skip it
     *
     * @param callable(Router): void $routes
     *
     * @throws InvalidArgumentException
     * @throws LogicException
     */
    private function cachedRouter(callable $routes): Router
    {
        $router = new Router();
        if (!$router->useRouteCache($this->file)) {
            $routes($router);
        }

        return $router;
    }

    /**
     * @throws Throwable
     */
    private function handle(Router $router, string $path): ResponseInterface
    {
        $handler = new JaguaRequestHandler($router, $this->factory);

        return $handler->handle($this->factory->createServerRequest('GET', $path));
    }
}
