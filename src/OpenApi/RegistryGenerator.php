<?php

/**
 * Holds logic to generate an OpenAPI specification from the WordPress route registry
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\OpenApi;

use function array_filter;
use function array_key_exists;
use function explode;
use function in_array;
use function is_array;
use function is_string;
use function rest_get_server;
use function strtolower;
use function trim;

/**
 * Discovers every route registered in WordPress through
 * WP_REST_Server::get_routes(), which covers core routes, routes of other
 * plugins and FastEndpoints routes alike. The documentation is generic: the
 * registry only holds the argument schemas given to register_rest_route(), so
 * FastEndpoints routes are meant to be enriched by the SpecGenerator.
 *
 * Expects to run after the 'rest_api_init' action, when every route is
 * registered.
 */
final class RegistryGenerator
{
    public function __construct(
        private string $title,
        private string $version,
    ) {}

    /**
     * Generates the OpenAPI specification of every registered route
     *
     * @param  string|null  $excludePath  Path left out of the specification, typically the one serving it.
     */
    public function generate(?string $excludePath = null): array
    {
        $paths = [];

        foreach (rest_get_server()->get_routes() as $route => $endpoints) {
            [$path, $patterns] = RouteConverter::convert($route);
            if ($path === $excludePath) {
                continue;
            }

            foreach ($endpoints as $endpoint) {
                if (! is_array($endpoint) || ! isset($endpoint['methods'])) {
                    continue;
                }

                foreach ($this->methods($endpoint['methods']) as $method) {
                    $paths[$path][$method] = $this->operation($endpoint, $method, $patterns);
                }
            }
        }

        return [
            'openapi' => '3.0.3',
            'info' => ['title' => $this->title, 'version' => $this->version],
            'paths' => $paths,
        ];
    }

    /**
     * Normalizes the methods of a route endpoint, which WordPress accepts as
     * a string, a list or a map of method names
     *
     * @param  string|array  $methods
     * @return array<string>
     */
    private function methods(string|array $methods): array
    {
        if (is_string($methods)) {
            $methods = explode(',', $methods);
        }

        $normalized = [];
        foreach ($methods as $key => $value) {
            $method = is_string($key) ? $key : $value;
            if (is_string($method)) {
                $normalized[] = strtolower(trim($method));
            }
        }

        return $normalized;
    }

    /**
     * Builds the generic operation of a route endpoint from its argument
     * schemas. Arguments matching a route named group are path parameters;
     * the rest are query parameters on read methods and request body
     * properties on write methods, which is how WordPress reads them.
     *
     * @param  array<string, string>  $patterns  Route regex patterns per parameter name.
     */
    private function operation(array $endpoint, string $method, array $patterns): array
    {
        $operation = ['responses' => ['200' => ['description' => 'Successful response']]];

        $parameters = [];
        $body = [];
        foreach ($endpoint['args'] ?? [] as $name => $arg) {
            if (! is_array($arg)) {
                continue;
            }

            $schema = $this->schema($arg);
            $required = (bool) ($arg['required'] ?? false);

            $in = array_key_exists($name, $patterns)
                ? 'path'
                : (in_array($method, ['post', 'put', 'patch'], true) ? 'body' : 'query');

            if ($in === 'body') {
                $body[$name] = ['schema' => $schema, 'required' => $required];

                continue;
            }

            if ($in === 'path') {
                $required = true;
                if (isset($patterns[$name]) && ($schema['type'] ?? null) === 'string') {
                    $schema['pattern'] = $patterns[$name];
                }
            }

            $parameters[] = array_filter([
                'name' => $name,
                'in' => $in,
                'required' => $required,
                'schema' => $schema,
            ]);
        }

        if ($parameters !== []) {
            $operation['parameters'] = $parameters;
        }

        if ($body !== []) {
            $properties = [];
            $required = [];
            foreach ($body as $name => $entry) {
                $properties[$name] = $entry['schema'];
                if ($entry['required']) {
                    $required[] = $name;
                }
            }

            $schema = ['type' => 'object', 'properties' => $properties];
            if ($required !== []) {
                $schema['required'] = $required;
            }

            $operation['requestBody'] = [
                'content' => ['application/json' => ['schema' => $schema]],
            ];
            if ($required !== []) {
                $operation['requestBody']['required'] = true;
            }
        }

        return $operation;
    }

    /**
     * Converts a WordPress argument schema into an OpenAPI schema. WordPress
     * validates against a JSON Schema draft-04 subset, so arrays of types are
     * reduced to a single type plus nullability. validate_callback and
     * sanitize_callback have no OpenAPI equivalent and are dropped.
     */
    private function schema(array $arg): array
    {
        $schema = [];

        $type = $arg['type'] ?? null;
        if (is_array($type)) {
            if (in_array('null', $type, true)) {
                $schema['nullable'] = true;
            }
            $type = null;
            foreach ($arg['type'] as $candidate) {
                if ($candidate !== 'null') {
                    $type = $candidate;

                    break;
                }
            }
        }
        if (is_string($type)) {
            $schema = ['type' => $type] + $schema;
        }

        foreach (['enum', 'format', 'default', 'description'] as $key) {
            if (isset($arg[$key])) {
                $schema[$key] = $arg[$key];
            }
        }

        if (isset($arg['items']) && is_array($arg['items'])) {
            $schema['items'] = $this->schema($arg['items']);
        }

        if (isset($arg['properties']) && is_array($arg['properties'])) {
            foreach ($arg['properties'] as $name => $property) {
                if (is_array($property)) {
                    $schema['properties'][$name] = $this->schema($property);
                }
            }
        }

        return $schema;
    }
}
