<?php
/**
 * Jagua PSR-HTTP - PSR-15 request handler for the Jagua router
 *
 * @link        https://github.com/matecat/jagua-psr-http
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\PsrHttp\Tests\Fixtures;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * Throws a RuntimeException with the message "handler"
 */
final class ThrowingHandler implements RequestHandlerInterface
{
    /**
     * @throws RuntimeException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        throw new RuntimeException('handler');
    }
}
