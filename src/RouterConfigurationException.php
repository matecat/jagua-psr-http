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
 * The router holds a route or a route cache JaguaRequestHandler cannot serve
 *
 * It reports a route file to fix, not a condition to catch: phpstan.neon lists it as unchecked.
 */
final class RouterConfigurationException extends LogicException
{
}
