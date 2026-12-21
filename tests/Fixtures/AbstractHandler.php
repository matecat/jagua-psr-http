<?php
/**
 * Jagua PSR-HTTP - PSR-15 request handler for the Jagua router
 *
 * @link        https://github.com/matecat/jagua-psr-http
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\PsrHttp\Tests\Fixtures;

use Psr\Http\Server\RequestHandlerInterface;

/**
 * A handler class that cannot be built with new: only a container entry can serve a route that names it
 */
abstract class AbstractHandler implements RequestHandlerInterface
{
}
