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
 * A Klein-style controller: its methods are valid Jagua callbacks, but it does not implement RequestHandlerInterface
 */
final class NotAHandler
{
    public function show(): string
    {
        return '';
    }

    public static function staticShow(): string
    {
        return '';
    }

    public function handle(): string
    {
        return '';
    }
}
