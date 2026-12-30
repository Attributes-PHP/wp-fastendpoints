<?php

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Tests\Helpers;

/**
 * Fake WP_REST_Server for unit tests, holding the routes rest_get_server()
 * should report.
 */
class FakeRestServer
{
    public static array $routes = [];

    public function get_routes(): array
    {
        return self::$routes;
    }
}
