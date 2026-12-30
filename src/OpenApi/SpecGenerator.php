<?php

/**
 * Holds logic to generate an OpenAPI specification from a router endpoints
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\OpenApi;

use Attributes\Strictify\BaseModel;
use Attributes\Strictify\CallConfigs;
use Attributes\Strictify\Depends;
use Attributes\Wp\FastEndpoints\Contracts\Http\Endpoint as EndpointContract;
use Attributes\Wp\FastEndpoints\Contracts\Http\Router as RouterContract;
use Attributes\Wp\FastEndpoints\Endpoint;
use Attributes\Wp\FastEndpoints\Options\BaseOption;
use Attributes\Wp\FastEndpoints\Options\Body;
use Attributes\Wp\FastEndpoints\Options\Cookie;
use Attributes\Wp\FastEndpoints\Options\File;
use Attributes\Wp\FastEndpoints\Options\Header;
use Attributes\Wp\FastEndpoints\Options\Json;
use Attributes\Wp\FastEndpoints\Options\Url;
use Closure;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use WP_REST_Request;
use WP_REST_Response;

use function array_filter;
use function array_key_exists;
use function array_map;
use function count;
use function explode;
use function in_array;
use function is_array;
use function is_object;
use function is_string;
use function is_subclass_of;
use function strtolower;
use function trim;

/**
 * Derives an OpenAPI specification from the endpoints of a router, the same
 * way FastAPI derives it from type hints: handler signatures describe the
 * input, the model given to Endpoint::returns() describes the output, and the
 * #[OpenApi] attribute documents what the code cannot say.
 *
 * Expects the endpoints to be already registered (the 'rest_api_init' action
 * already ran), so that their full routes are available.
 */
final class SpecGenerator
{
    public function __construct(
        private string $title,
        private string $version,
    ) {}

    /**
     * Generates the OpenAPI specification of a router and its sub-routers
     *
     * @param  EndpointContract|null  $exclude  Endpoint left out of the specification, typically the one serving it.
     */
    public function generate(RouterContract $router, ?EndpointContract $exclude = null): array
    {
        $schemas = new SchemaGenerator;
        $paths = [];

        foreach ($this->endpoints($router) as $endpoint) {
            if ($endpoint === $exclude) {
                continue;
            }

            ['path' => $path, 'methods' => $methods] = $this->operation($endpoint, $schemas);
            foreach ($methods as $method => $operation) {
                $paths[$path][$method] = $operation;
            }
        }

        return [
            'openapi' => '3.0.3',
            'info' => ['title' => $this->title, 'version' => $this->version],
            'paths' => $paths,
            'components' => ['schemas' => $schemas->getComponents()],
        ];
    }

    /**
     * Generates the complete OpenAPI specification: every route registered in
     * WordPress is discovered from the route registry, and the endpoints of
     * the given router are enriched with the metadata derived from their
     * declarations
     *
     * @param  EndpointContract|null  $exclude  Endpoint left out of the specification, typically the one serving it.
     */
    public function generateComplete(RouterContract $router, ?EndpointContract $exclude = null): array
    {
        $spec = $this->generate($router, $exclude);

        $excludePath = null;
        if ($exclude !== null && $exclude->getFullRoute() !== '') {
            $excludePath = RouteConverter::convert($exclude->getFullRoute())[0];
        }

        $complete = (new RegistryGenerator($this->title, $this->version))->generate($excludePath);
        foreach ($spec['paths'] as $path => $operations) {
            foreach ($operations as $method => $operation) {
                $complete['paths'][$path][$method] = $operation;
            }
        }

        if ($spec['components']['schemas'] !== []) {
            $complete['components'] = $spec['components'];
        }

        return $complete;
    }

    /**
     * Retrieves the concrete endpoints of a router and its sub-routers
     *
     * @return iterable<Endpoint>
     */
    private function endpoints(RouterContract $router): iterable
    {
        foreach ($router->getEndpoints() as $endpoint) {
            if ($endpoint instanceof Endpoint) {
                yield $endpoint;
            }
        }

        foreach ($router->getSubRouters() as $subRouter) {
            yield from $this->endpoints($subRouter);
        }
    }

    /**
     * Builds the path and the operations of an endpoint
     *
     * @return array{path: string, methods: array<string, array>}
     */
    private function operation(Endpoint $endpoint, SchemaGenerator $schemas): array
    {
        [$path, $patterns] = RouteConverter::convert($endpoint->getFullRoute());
        $operation = ['responses' => $this->responses($endpoint, $schemas)];

        $function = $this->reflect($endpoint->getHandler());
        if ($function !== null) {
            $docs = ($function->getAttributes(OpenApi::class)[0] ?? null)?->newInstance();
            if ($docs !== null) {
                if ($docs->summary !== null) {
                    $operation['summary'] = $docs->summary;
                }
                if ($docs->description !== null) {
                    $operation['description'] = $docs->description;
                }
                if ($docs->tags !== []) {
                    $operation['tags'] = $docs->tags;
                }
                if ($docs->deprecated) {
                    $operation['deprecated'] = true;
                }
            }

            ['parameters' => $parameters, 'requestBody' => $requestBody] = $this->inputs(
                $function,
                $patterns,
                $schemas,
            );
            if ($parameters !== []) {
                $operation['parameters'] = $parameters;
            }
            if ($requestBody !== null) {
                $operation['requestBody'] = $requestBody;
            }
        }

        $methods = [];
        foreach (explode(',', $endpoint->getMethod()) as $method) {
            $methods[strtolower(trim($method))] = $operation;
        }

        return ['path' => $path, 'methods' => $methods];
    }

    /**
     * Reflects an endpoint handler, when its callable form allows it
     */
    private function reflect(callable $handler): ?ReflectionFunctionAbstract
    {
        return match (true) {
            $handler instanceof Closure, is_string($handler) => new ReflectionFunction($handler),
            is_array($handler) => new ReflectionMethod($handler[0], $handler[1]),
            default => null,
        };
    }

    /**
     * Derives the parameters and the request body of an operation from the
     * handler signature, following the same resolution rules the dependency
     * container uses at runtime
     *
     * @param  array<string, string>  $patterns  Route regex patterns per parameter name.
     * @return array{parameters: array, requestBody: ?array}
     */
    private function inputs(
        ReflectionFunctionAbstract $function,
        array $patterns,
        SchemaGenerator $schemas,
    ): array {
        $configs = ($function->getAttributes(CallConfigs::class)[0] ?? null)?->newInstance();
        $generator = $configs?->getAliasGenerator();

        $parameters = [];
        $body = [];
        $files = false;

        foreach ($function->getParameters() as $parameter) {
            if ($parameter->isVariadic() || $parameter->getAttributes(Depends::class) !== []) {
                continue;
            }

            $type = $parameter->getType();
            $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;
            if (in_array($typeName, [WP_REST_Request::class, WP_REST_Response::class, Endpoint::class], true)) {
                continue;
            }

            $option = $this->option($parameter);
            $name = $option['name'] ?? $schemas->fieldName($parameter, $generator);
            $schema = $schemas->forType($type, $parameter->getAttributes());
            $required = ! $parameter->isDefaultValueAvailable() && ! ($type?->allowsNull() ?? false);

            $in = $option['in'] ?? null;
            // A model type-hint without an option attribute reads the request payload
            if ($in === null && $this->isModelType($type)) {
                $in = 'body';
            }
            // Any other type-hint reads the url parameters first, then the query parameters
            if ($in === null) {
                $in = array_key_exists($name, $patterns) ? 'path' : 'query';
            }

            if ($in === 'body' || $in === 'file') {
                if ($in === 'file') {
                    $files = true;
                    $schema = ['type' => 'string', 'format' => 'binary'];
                    // File options always read a named entry, never the whole payload
                    $option['name'] ??= $name;
                }

                $body[] = [
                    'name' => $option['name'] ?? null,
                    'field' => $name,
                    'schema' => $schema,
                    'required' => $required,
                ];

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

        return ['parameters' => $parameters, 'requestBody' => $this->requestBody($body, $files)];
    }

    /**
     * Retrieves the source an option attribute reads, if the parameter declares one
     *
     * @return array{name: ?string, in: string}|null
     */
    private function option(ReflectionParameter $parameter): ?array
    {
        foreach ($parameter->getAttributes() as $attribute) {
            $class = $attribute->getName();
            if (! is_subclass_of($class, BaseOption::class)) {
                continue;
            }

            $arguments = $attribute->getArguments();

            return [
                'name' => $arguments[0] ?? $arguments['name'] ?? null,
                'in' => match (true) {
                    is_a($class, Url::class, true) => 'path',
                    is_a($class, Header::class, true) => 'header',
                    is_a($class, Cookie::class, true) => 'cookie',
                    is_a($class, Json::class, true), is_a($class, Body::class, true) => 'body',
                    is_a($class, File::class, true) => 'file',
                    // shortcut: Any reads from every source and is documented as
                    // query, when to upgrade: OpenAPI gains an "any" location
                    default => 'query',
                },
            ];
        }

        return null;
    }

    /**
     * Whether a type-hint declares a BaseModel arm, which the container hydrates
     * from the request payload
     */
    private function isModelType(?ReflectionType $type): bool
    {
        if ($type instanceof ReflectionNamedType) {
            return ! $type->isBuiltin() && is_subclass_of($type->getName(), BaseModel::class);
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $arm) {
                if ($this->isModelType($arm)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Assembles the request body from the payload-reading parameters. A single
     * parameter without an explicit name reads the whole payload, otherwise
     * each parameter reads its named entry.
     *
     * @param  array<array{name: ?string, field: string, schema: array, required: bool}>  $body
     */
    private function requestBody(array $body, bool $files): ?array
    {
        if ($body === []) {
            return null;
        }

        $required = false;
        foreach ($body as $entry) {
            $required = $required || $entry['required'];
        }

        if (count($body) === 1 && $body[0]['name'] === null) {
            $schema = $body[0]['schema'];
        } else {
            $properties = [];
            $requiredFields = [];
            foreach ($body as $entry) {
                $key = $entry['name'] ?? $entry['field'];
                $properties[$key] = $entry['schema'];
                if ($entry['required']) {
                    $requiredFields[] = $key;
                }
            }

            $schema = ['type' => 'object', 'properties' => $properties];
            if ($requiredFields !== []) {
                $schema['required'] = $requiredFields;
            }
        }

        $requestBody = [
            'content' => [
                $files ? 'multipart/form-data' : 'application/json' => ['schema' => $schema],
            ],
        ];
        if ($required) {
            $requestBody['required'] = true;
        }

        return $requestBody;
    }

    /**
     * Derives the responses of an operation from the model given to
     * Endpoint::returns(), when any
     */
    private function responses(Endpoint $endpoint, SchemaGenerator $schemas): array
    {
        $response = ['description' => 'Successful response'];

        $schema = $endpoint->getResponseSchema();
        $class = is_object($schema) ? $schema::class : $schema;
        if (is_string($class) && is_subclass_of($class, BaseModel::class)) {
            $response['content'] = [
                'application/json' => ['schema' => $schemas->forModel($class)],
            ];
        }

        return ['200' => $response];
    }
}
