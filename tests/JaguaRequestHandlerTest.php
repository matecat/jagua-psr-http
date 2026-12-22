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
use JsonException;
use Matecat\Jagua\PsrHttp\JaguaRequestHandler;
use Matecat\Jagua\PsrHttp\RouterConfigurationException;
use Matecat\Jagua\PsrHttp\Tests\Fixtures\AbstractHandler;
use Matecat\Jagua\PsrHttp\Tests\Fixtures\EchoHandler;
use Matecat\Jagua\PsrHttp\Tests\Fixtures\GreetingHandler;
use Matecat\Jagua\PsrHttp\Tests\Fixtures\OtherEchoHandler;
use Matecat\Jagua\PsrHttp\Tests\Fixtures\ThrowingHandler;
use Matecat\Jagua\Request;
use Matecat\Jagua\Router;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use stdClass;
use Throwable;

#[CoversClass(JaguaRequestHandler::class)]
final class JaguaRequestHandlerTest extends TestCase
{
    private Router $router;

    private Psr17Factory $factory;

    /**
     * @throws InvalidArgumentException
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->router = new Router();
        $this->factory = new Psr17Factory();
    }

    /**
     * A GET with a param reaches the handler the route names, with the param as an attribute
     *
     * @param array{string, string}|string $callback
     *
     * @throws Throwable
     */
    #[DataProvider('callbacksThatNameAHandler')]
    public function testAMatchedRouteRunsItsHandlerWithTheParams(array|string $callback): void
    {
        $this->router->get('/users/[i:id]', $callback);

        $response = $this->handle($this->request('GET', '/users/7'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(EchoHandler::class, $response->getHeaderLine('X-Handler'));
        $this->assertSame(['id' => '7'], self::attributes($response));
    }

    /**
     * @return array<string, array{array{string, string}|string}>
     */
    public static function callbacksThatNameAHandler(): array
    {
        return [
            'class and method' => [[EchoHandler::class, 'handle']],
            'bare class' => [EchoHandler::class],
        ];
    }

    /**
     * A route gives a handler the params Jagua's own dispatch gives a Jagua route on the same URI: each value is
     * rawurldecode()d ("%20" and "%2F" are decoded, "+" stays), an absent optional param and the numbered groups of
     * a custom regex route set nothing
     *
     * @param array<string, string> $expected
     *
     * @throws Throwable
     */
    #[DataProvider('routeParams')]
    public function testParamsAreTheOnesJaguaDispatchGives(string $route, string $uri, array $expected): void
    {
        $jagua = new Router();
        $named = null;
        $jagua->get($route, static function (Request $request) use (&$named): void {
            $named = $request->paramsNamed()->all();
        });
        $this->router->get($route, [EchoHandler::class, 'handle']);

        $jagua->handle(new Request(server: ['REQUEST_URI' => $uri, 'REQUEST_METHOD' => 'GET'], body: ''));

        $this->assertSame($expected, $named);
        $this->assertSame($expected, $this->attributesFor($uri));
    }

    /**
     * @return array<string, array{string, string, array<string, string>}>
     */
    public static function routeParams(): array
    {
        return [
            'space' => ['/files/[:name]', '/files/a%20b', ['name' => 'a b']],
            'slash' => ['/files/[:name]', '/files/a%2Fb', ['name' => 'a/b']],
            'plus' => ['/files/[:name]', '/files/a+b', ['name' => 'a+b']],
            'absent optional param' => ['/posts/[i:page]?', '/posts', []],
            'numbered group' => ['@^/n/(\d+)$', '/n/5', []],
        ];
    }

    /**
     * An optional param absent from the URI sets no attribute: a value set before the handler stays
     *
     * @throws Throwable
     */
    public function testAnAbsentOptionalParamSetsNoAttribute(): void
    {
        $this->router->get('/posts/[i:page]?', [EchoHandler::class, 'handle']);

        $response = $this->handle($this->request('GET', '/posts')->withAttribute('page', 'set-before'));

        $this->assertSame(['page' => 'set-before'], self::attributes($response));
    }

    /**
     * Of two routes on one path, the one for the request method runs
     *
     * @throws Throwable
     */
    public function testTheRouteForTheRequestMethodRuns(): void
    {
        $this->router->get('/users/[i:id]', [EchoHandler::class, 'handle']);
        $this->router->post('/users/[i:id]', [OtherEchoHandler::class, 'handle']);

        $response = $this->handle($this->request('POST', '/users/7'));

        $this->assertSame(OtherEchoHandler::class, $response->getHeaderLine('X-Handler'));
    }

    /**
     * Of the routes that match path and method, the first one registered runs, as in Jagua's dispatch; a route
     * registered before it on the same path with another method does not
     *
     * @throws Throwable
     */
    public function testTheFirstMatchingRouteRuns(): void
    {
        $this->router->post('/users/[i:id]', [EchoHandler::class, 'handle']);
        $this->router->get('/users/[i:id]', [OtherEchoHandler::class, 'handle']);
        $this->router->get('/users/[i:id]', [EchoHandler::class, 'handle']);

        $response = $this->handle($this->request('GET', '/users/7'));

        $this->assertSame(OtherEchoHandler::class, $response->getHeaderLine('X-Handler'));
    }

    /**
     * Jagua matches a HEAD request to GET routes
     *
     * @throws Throwable
     */
    public function testHeadRunsTheGetRoute(): void
    {
        $this->router->get('/users/[i:id]', [EchoHandler::class, 'handle']);

        $response = $this->handle($this->request('HEAD', '/users/7'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(EchoHandler::class, $response->getHeaderLine('X-Handler'));
    }

    /**
     * A PSR-7 URI may have an empty path; Jagua paths start with "/", so it is matched as "/"
     *
     * @throws Throwable
     */
    public function testAnEmptyPathMatchesTheRoot(): void
    {
        $this->router->get('/', [EchoHandler::class, 'handle']);

        $request = $this->factory->createServerRequest('GET', 'http://example.com');
        $this->assertSame('', $request->getUri()->getPath());

        $this->assertSame(200, $this->handle($request)->getStatusCode());
    }

    /**
     * No route on the path, or a path its route pattern rejects ("abc" is no integer): an empty 404 without Allow
     *
     * @throws Throwable
     */
    #[DataProvider('pathsWithoutARoute')]
    public function testAPathWithoutARouteGives404(string $path): void
    {
        $this->router->get('/users/[i:id]', [EchoHandler::class, 'handle']);

        $response = $this->handle($this->request('GET', $path));

        $this->assertEmptyAnswer(404, $response);
        $this->assertFalse($response->hasHeader('Allow'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function pathsWithoutARoute(): array
    {
        return ['no route on the path' => ['/posts'], 'pattern rejects the path' => ['/users/abc']];
    }

    /**
     * Routes on the path with other methods: an empty 405 whose Allow lists their methods
     *
     * @throws Throwable
     */
    public function testAnotherMethodOnThePathGives405WithAllow(): void
    {
        $this->router->get('/users/[i:id]', [EchoHandler::class, 'handle']);
        $this->router->delete('/users/[i:id]', [EchoHandler::class, 'handle']);

        $response = $this->handle($this->request('PUT', '/users/7'));

        $this->assertEmptyAnswer(405, $response);
        $this->assertSame('GET, DELETE', $response->getHeaderLine('Allow'));
    }

    /**
     * HEAD matches GET routes only: on a POST-only path it gets a 405 that allows POST
     *
     * @throws Throwable
     */
    public function testHeadOnAPostOnlyPathGives405(): void
    {
        $this->router->post('/users/[i:id]', [EchoHandler::class, 'handle']);

        $response = $this->handle($this->request('HEAD', '/users/7'));

        $this->assertEmptyAnswer(405, $response);
        $this->assertSame('POST', $response->getHeaderLine('Allow'));
    }

    /**
     * Allow names each method once, in registration order
     *
     * @throws Throwable
     */
    public function testAllowListsEachMethodOnce(): void
    {
        $this->router->get('/users/[i:id]', [EchoHandler::class, 'handle']);
        $this->router->post('/users/[i:id]', [EchoHandler::class, 'handle']);
        $this->router->get('/users/[i:id]', [OtherEchoHandler::class, 'handle']);
        $this->router->respond(['PATCH', 'POST'], '/users/[i:id]', [EchoHandler::class, 'handle']);

        $response = $this->handle($this->request('PUT', '/users/7'));

        $this->assertSame('GET, POST, PATCH', $response->getHeaderLine('Allow'));
    }

    /**
     * OPTIONS with no OPTIONS route on the path: an empty 200 whose Allow lists the methods, as Jagua answers it
     *
     * @throws Throwable
     */
    public function testOptionsWithoutAnOptionsRouteGives200WithAllow(): void
    {
        $this->router->get('/users/[i:id]', [EchoHandler::class, 'handle']);

        $response = $this->handle($this->request('OPTIONS', '/users/7'));

        $this->assertEmptyAnswer(200, $response);
        $this->assertSame('GET', $response->getHeaderLine('Allow'));
    }

    /**
     * An OPTIONS route runs its handler like any other route
     *
     * @throws Throwable
     */
    public function testAnOptionsRouteRunsItsHandler(): void
    {
        $this->router->get('/users/[i:id]', [EchoHandler::class, 'handle']);
        $this->router->options('/users/[i:id]', [OtherEchoHandler::class, 'handle']);

        $response = $this->handle($this->request('OPTIONS', '/users/7'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(OtherEchoHandler::class, $response->getHeaderLine('X-Handler'));
    }

    /**
     * Jagua compares the method as sent: "get" runs no GET route and "options" is no OPTIONS request, so both get a
     * 405 that allows GET
     *
     * @throws Throwable
     */
    #[DataProvider('lowercaseMethods')]
    public function testAMethodInAnotherCaseGives405(string $method): void
    {
        $this->router->get('/users/[i:id]', [EchoHandler::class, 'handle']);

        $response = $this->handle($this->request($method, '/users/7'));

        $this->assertEmptyAnswer(405, $response);
        $this->assertSame('GET', $response->getHeaderLine('Allow'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function lowercaseMethods(): array
    {
        return ['get' => ['get'], 'options' => ['options']];
    }

    /**
     * A NUL byte in the path: an empty 400, before any route runs
     *
     * @throws Throwable
     */
    public function testANulByteGives400(): void
    {
        $this->router->get('/users/[:id]', [ThrowingHandler::class, 'handle']);

        $response = $this->handle($this->request('GET', '/users/%00'));

        $this->assertEmptyAnswer(400, $response);
    }

    /**
     * An exception from the route handler leaves the request handler as it is
     *
     * @throws Throwable
     */
    public function testAnExceptionFromTheHandlerPropagates(): void
    {
        $this->router->get('/boom', [ThrowingHandler::class, 'handle']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('handler');
        $this->handle($this->request('GET', '/boom'));
    }

    /**
     * The container builds a handler it has, here one with a constructor argument
     *
     * @throws Throwable
     */
    public function testTheContainerBuildsAHandlerItHas(): void
    {
        $this->router->get('/greet', [GreetingHandler::class, 'handle']);
        $container = self::container([GreetingHandler::class => new GreetingHandler('hi')]);

        $response = $this->handle($this->request('GET', '/greet'), $container);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('hi', (string)$response->getBody());
    }

    /**
     * A route may name an abstract handler class when the container has an entry for it
     *
     * @throws Throwable
     */
    public function testTheContainerBuildsAnAbstractHandler(): void
    {
        $this->router->get('/users/[i:id]', [AbstractHandler::class, 'handle']);
        $container = self::container([AbstractHandler::class => new EchoHandler()]);

        $response = $this->handle($this->request('GET', '/users/7'), $container);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(EchoHandler::class, $response->getHeaderLine('X-Handler'));
    }

    /**
     * The container builds a handler named with its class alone, also an abstract one
     *
     * @throws Throwable
     */
    public function testTheContainerBuildsABareHandlerClass(): void
    {
        $this->router->get('/greet', GreetingHandler::class);
        $this->router->get('/users/[i:id]', AbstractHandler::class);
        $container = self::container([
            GreetingHandler::class => new GreetingHandler('hi'),
            AbstractHandler::class => new EchoHandler(),
        ]);

        $greeting = $this->handle($this->request('GET', '/greet'), $container);
        $user = $this->handle($this->request('GET', '/users/7'), $container);

        $this->assertSame('hi', (string)$greeting->getBody());
        $this->assertSame(EchoHandler::class, $user->getHeaderLine('X-Handler'));
    }

    /**
     * A handler the container does not have is built with new, as without a container
     *
     * @throws Throwable
     */
    public function testAHandlerTheContainerLacksIsBuiltDirectly(): void
    {
        $this->router->get('/users/[i:id]', [EchoHandler::class, 'handle']);

        $response = $this->handle($this->request('GET', '/users/7'), self::container([]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(EchoHandler::class, $response->getHeaderLine('X-Handler'));
    }

    /**
     * A container entry that is not a RequestHandlerInterface throws, naming what the container gave and for what
     *
     * @throws Throwable
     */
    public function testAContainerEntryThatIsNotAHandlerThrows(): void
    {
        $this->router->get('/users/[i:id]', [EchoHandler::class, 'handle']);
        $container = self::container([EchoHandler::class => new stdClass()]);

        $this->expectException(RouterConfigurationException::class);
        $this->expectExceptionMessage(
            'The container gave stdClass for ' . EchoHandler::class . ', which does not implement '
            . RequestHandlerInterface::class,
        );
        $this->handle($this->request('GET', '/users/7'), $container);
    }

    /**
     * An exception of the container leaves handle() as it is
     *
     * @throws Throwable
     */
    public function testAContainerExceptionPropagates(): void
    {
        $this->router->get('/users/[i:id]', [EchoHandler::class, 'handle']);
        $failure = new class ('container') extends RuntimeException implements ContainerExceptionInterface {
        };

        try {
            $this->handle($this->request('GET', '/users/7'), self::container([EchoHandler::class => $failure]));
            $this->fail('The container exception did not propagate');
        } catch (ContainerExceptionInterface $e) {
            $this->assertSame($failure, $e);
        }
    }

    /**
     * The response has the status and no body: an answer the request handler built itself
     */
    private function assertEmptyAnswer(int $status, ResponseInterface $response): void
    {
        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame('', (string)$response->getBody());
    }

    private function request(string $method, string $uri): ServerRequestInterface
    {
        return $this->factory->createServerRequest($method, $uri);
    }

    /**
     * @throws Throwable
     */
    private function handle(ServerRequestInterface $request, ?ContainerInterface $container = null): ResponseInterface
    {
        return (new JaguaRequestHandler($this->router, $this->factory, $container))->handle($request);
    }

    /**
     * A container over an array: get() throws an entry that is a container exception, and returns any other entry
     *
     * The handler calls get() only after has(), so get() needs no not-found case.
     *
     * @param array<string, object> $entries
     */
    private static function container(array $entries): ContainerInterface
    {
        return new readonly class ($entries) implements ContainerInterface {
            /**
             * @param array<string, object> $entries
             */
            public function __construct(private array $entries)
            {
            }

            /**
             * @throws ContainerExceptionInterface
             */
            public function get(string $id): object
            {
                $entry = $this->entries[$id];
                if ($entry instanceof ContainerExceptionInterface) {
                    throw $entry;
                }

                return $entry;
            }

            public function has(string $id): bool
            {
                return isset($this->entries[$id]);
            }
        };
    }

    /**
     * The request attributes the EchoHandler a GET request reaches got
     *
     * @return array<mixed>
     * @throws Throwable
     */
    private function attributesFor(string $uri): array
    {
        return self::attributes($this->handle($this->request('GET', $uri)));
    }

    /**
     * The request attributes an EchoHandler response carries
     *
     * @return array<mixed>
     * @throws JsonException
     */
    private static function attributes(ResponseInterface $response): array
    {
        return (array)json_decode((string)$response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
