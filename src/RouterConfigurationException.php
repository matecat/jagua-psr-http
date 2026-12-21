<?php
/**
 * Jagua PSR-HTTP - PSR-15 request handler for the Jagua router
 *
 * @link        https://github.com/matecat/jagua-psr-http
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\PsrHttp;

use LogicException;

/**
 * The routes, the route cache or the container hold something JaguaRequestHandler cannot serve
 *
 * It reports a route file or a container setup to fix, not a condition to catch: phpstan.neon lists it as unchecked.
 * Its message names routes, classes and the route cache state: write it to the log, never into a response.
 */
final class RouterConfigurationException extends LogicException
{
}
