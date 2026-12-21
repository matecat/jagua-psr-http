<?php
/**
 * Jagua PSR-HTTP - PSR-15 request handler for the Jagua router
 *
 * @link        https://github.com/matecat/jagua-psr-http
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\PsrHttp\Tests\Fixtures;

/**
 * An EchoHandler with another class name, to tell two routes apart
 */
final class OtherEchoHandler extends EchoHandler
{
}
