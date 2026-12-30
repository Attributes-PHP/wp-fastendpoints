<?php

/**
 * Holds logic to convert WordPress routes into OpenAPI paths
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\OpenApi;

use function preg_replace;
use function preg_replace_callback;

/**
 * Converts WordPress regex routes into OpenAPI path templates. Named regex
 * groups become path templates and their regex is kept as the parameter
 * pattern.
 */
final class RouteConverter
{
    /**
     * shortcut: nested groups inside a named group are not parsed, when to
     * upgrade: if a route needs them
     *
     * @return array{string, array<string, string>} The path and the patterns per parameter name.
     */
    public static function convert(string $route): array
    {
        $patterns = [];
        // Endpoint::register() joins the namespace and the route with a slash
        // while the route already starts with one
        $route = (string) preg_replace('#/{2,}#', '/', $route);
        $path = (string) preg_replace_callback(
            '/\(\?P<([A-Za-z_][A-Za-z0-9_]*)>([^)]+)\)/',
            static function (array $matches) use (&$patterns): string {
                $patterns[$matches[1]] = $matches[2];

                return '{'.$matches[1].'}';
            },
            $route,
        );

        return [$path, $patterns];
    }
}
