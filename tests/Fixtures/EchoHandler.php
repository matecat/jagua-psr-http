<?php
/**
 * Jagua PSR-HTTP - PSR-15 request handler for the Jagua router
 *
 * @link        https://github.com/matecat/jagua-psr-http
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\PsrHttp\Tests\Fixtures;

use JsonException;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Answers 200 with its class name in X-Handler and the request attributes as a JSON body
 */
class EchoHandler implements RequestHandlerInterface
{
    /**
     * @throws JsonException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(
            200,
            ['X-Handler' => static::class],
            json_encode($request->getAttributes(), JSON_THROW_ON_ERROR)
        );
    }
}
