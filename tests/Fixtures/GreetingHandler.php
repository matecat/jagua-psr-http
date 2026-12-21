<?php
/**
 * Jagua PSR-HTTP - PSR-15 request handler for the Jagua router
 *
 * @link        https://github.com/matecat/jagua-psr-http
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\PsrHttp\Tests\Fixtures;

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * A handler with a constructor argument: only a container can build it. Answers 200 with its greeting as the body
 */
final readonly class GreetingHandler implements RequestHandlerInterface
{
    public function __construct(private string $greeting)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(200, [], $this->greeting);
    }
}
