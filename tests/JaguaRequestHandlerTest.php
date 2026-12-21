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
use Matecat\Jagua\PsrHttp\Tests\Fixtures\EchoHandler;
use Matecat\Jagua\PsrHttp\Tests\Fixtures\OtherEchoHandler;
use Matecat\Jagua\PsrHttp\Tests\Fixtures\ThrowingHandler;
use Matecat\Jagua\Router;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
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
     * @throws Throwable
     */
    public function testAMatchedRouteRunsItsHandlerWithTheParams(): void
    {
        $this->router->get('/users/[i:id]', [EchoHandler::class, 'handle']);

        $response = $this->handle($this->request('GET', '/users/7'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(EchoHandler::class, $response->getHeaderLine('X-Handler'));
        $this->assertSame(['id' => '7'], self::attributes($response));
    }

    /**
     * A param is decoded with rawurldecode(), as Jagua's dispatch does: "%20" and "%2F" are decoded, "+" stays
     *
     * @throws Throwable
     */
    public function testParamsArePercentDecodedLikeJaguaDispatch(): void
    {
        $this->router->get('/files/[:name]', [EchoHandler::class, 'handle']);

        $this->assertSame(['name' => 'a b'], $this->attributesFor('/files/a%20b'));
        $this->assertSame(['name' => 'a/b'], $this->attributesFor('/files/a%2Fb'));
        $this->assertSame(['name' => 'a+b'], $this->attributesFor('/files/a+b'));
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
     * The numbered groups of a custom regex route are not attributes: only named params are
     *
     * @throws Throwable
     */
    public function testIntegerCapturesAreNotAttributes(): void
    {
        $this->router->get('@^/n/(\d+)$', [EchoHandler::class, 'handle']);

        $this->assertSame([], $this->attributesFor('/n/5'));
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

    private function request(string $method, string $uri): ServerRequestInterface
    {
        return $this->factory->createServerRequest($method, $uri);
    }

    /**
     * @throws Throwable
     */
    private function handle(ServerRequestInterface $request): ResponseInterface
    {
        return (new JaguaRequestHandler($this->router, $this->factory))->handle($request);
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
