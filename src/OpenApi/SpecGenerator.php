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
use ReflectionException;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use Throwable;
use WP_REST_Request;
use WP_REST_Response;

use function array_column;
use function array_filter;
use function array_key_exists;
use function array_replace;
use function array_values;
use function count;
use function defined;
use function explode;
use function in_array;
use function is_callable;
use function is_object;
use function is_string;
use function is_subclass_of;
use function preg_replace;
use function preg_replace_callback;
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
     * @param  OpenApi|null  $docs  Document-level fields, winning over the derived ones.
     */
    public function generate(RouterContract $router, ?EndpointContract $exclude = null, ?OpenApi $docs = null): array
    {
        $schemas = new SchemaGenerator;
        $paths = [];
        $secured = false;

        foreach ($this->endpoints($router) as $endpoint) {
            if ($endpoint === $exclude) {
                continue;
            }

            ['path' => $path, 'methods' => $methods] = $this->operation($endpoint, $schemas);
            foreach ($methods as $method => $operation) {
                $paths[$path][$method] = $operation;
                $secured = $secured || isset($operation['security']);
            }
        }

        $components = [];
        $modelSchemas = $schemas->getComponents();
        if ($modelSchemas !== []) {
            $components['schemas'] = $modelSchemas;
        }
        if ($secured) {
            $components['securitySchemes'] = [
                'basicAuth' => [
                    'type' => 'http',
                    'scheme' => 'basic',
                    'description' => 'Authenticate with a WordPress username and an Application Password.',
                ],
                'cookieAuth' => [
                    'type' => 'apiKey',
                    'in' => 'cookie',
                    'name' => defined('LOGGED_IN_COOKIE') ? LOGGED_IN_COOKIE : 'wordpress_logged_in_{COOKIEHASH}',
                    'description' => 'WordPress logged-in cookie. Must be used together with nonceAuth.',
                ],
                'nonceAuth' => [
                    'type' => 'apiKey',
                    'in' => 'header',
                    'name' => 'X-WP-Nonce',
                    'description' => 'WordPress REST nonce for the wp_rest action. Must be used together with cookieAuth.',
                ],
            ];
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => $this->title, 'version' => $this->version],
            // OpenAPI maps must encode as JSON objects, and an empty PHP array
            // encodes as a JSON array, so the required paths map is cast when
            // empty: filters must replace it rather than write into it
            'paths' => $paths === [] ? (object) [] : $paths,
        ];
        if ($components !== []) {
            $spec['components'] = $components;
        }

        if ($docs !== null) {
            $spec = $this->document($spec, $docs);
        }

        return $spec;
    }

    /**
     * Applies the document-level fields of the OpenApi instance given to
     * Router::openapi(docs:). Declared fields win over the derived ones:
     * info merges over the derived title and version, and every other field
     * replaces its top-level key.
     */
    private function document(array $spec, OpenApi $docs): array
    {
        if ($docs->info !== []) {
            $spec['info'] = array_replace($spec['info'], $docs->info);
        }
        if ($docs->jsonSchemaDialect !== null) {
            $spec['jsonSchemaDialect'] = $docs->jsonSchemaDialect;
        }
        if ($docs->servers !== []) {
            $spec['servers'] = $docs->servers;
        }
        if ($docs->tags !== []) {
            $spec['tags'] = $docs->tags;
        }
        if ($docs->externalDocs !== []) {
            $spec['externalDocs'] = $docs->externalDocs;
        }
        if ($docs->security !== []) {
            $spec['security'] = $docs->security;
        }
        if ($docs->webhooks !== []) {
            $spec['webhooks'] = $docs->webhooks;
        }

        return $spec;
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
        [$path, $patterns] = $this->path($endpoint->getFullRoute());
        $operation = ['responses' => $this->responses($endpoint, $schemas)];

        $capabilities = $endpoint->getCapabilities();
        if ($capabilities !== []) {
            $operation['security'] = [
                ['cookieAuth' => [], 'nonceAuth' => []],
                ['basicAuth' => []],
            ];
            $operation['x-capabilities'] = $capabilities;
        }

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
                if ($docs->operationId !== null) {
                    $operation['operationId'] = $docs->operationId;
                }
                if ($docs->servers !== []) {
                    $operation['servers'] = $docs->servers;
                }
                if ($docs->security !== []) {
                    // Declared security replaces the one derived from hasCap()
                    $operation['security'] = $docs->security;
                }
                if ($docs->externalDocs !== []) {
                    $operation['externalDocs'] = $docs->externalDocs;
                }
            }

            ['parameters' => $parameters, 'requestBody' => $requestBody] = $this->inputs(
                $function,
                $patterns,
                $schemas,
                $endpoint->getDefinitions(),
            );
            if ($parameters !== []) {
                $operation['parameters'] = $parameters;
            }
            if ($requestBody !== null) {
                $operation['requestBody'] = $requestBody;
            }

            // Any required input can fail validation at runtime, which the
            // framework answers with a 422 error response
            $hasRequired = (bool) ($requestBody['required'] ?? false);
            foreach ($parameters as $parameter) {
                $hasRequired = $hasRequired || (bool) ($parameter['required'] ?? false);
            }
            if ($hasRequired) {
                $operation['responses']['422'] = ['description' => 'Validation failed'];
            }

            if ($docs !== null) {
                // Responses merge per status code, so an error response can be
                // declared without losing the derived ones
                foreach ($docs->responses as $status => $response) {
                    $operation['responses'][(string) $status] = $response;
                }
                // Extra keys win over everything derived above, so they merge last
                $operation = array_replace($operation, $docs->extra);
            }
        }

        $methods = [];
        foreach (explode(',', $endpoint->getMethod()) as $method) {
            $methods[strtolower(trim($method))] = $operation;
        }

        return ['path' => $path, 'methods' => $methods];
    }

    /**
     * Converts a WordPress route into an OpenAPI path. Named regex groups
     * become path templates and their regex is kept as the parameter pattern.
     * shortcut: nested groups inside a named group are not parsed, when to
     * upgrade: if a route needs them
     *
     * @return array{string, array<string, string>} The path and the patterns per parameter name.
     */
    private function path(string $fullRoute): array
    {
        $patterns = [];
        // Endpoint::register() joins the namespace and the route with a slash
        // while the route already starts with one
        $fullRoute = (string) preg_replace('#/{2,}#', '/', $fullRoute);
        $path = (string) preg_replace_callback(
            '/\(\?P<([A-Za-z_][A-Za-z0-9_]*)>([^)]+)\)/',
            static function (array $matches) use (&$patterns): string {
                $patterns[$matches[1]] = $matches[2];

                return '{'.$matches[1].'}';
            },
            $fullRoute,
        );

        return [$path, $patterns];
    }

    /**
     * Reflects an endpoint handler or a definition factory, when its callable
     * form allows it
     */
    private function reflect(callable $handler): ?ReflectionFunctionAbstract
    {
        try {
            if ($handler instanceof Closure) {
                return new ReflectionFunction($handler);
            }

            return new ReflectionFunction(Closure::fromCallable($handler));
        } catch (ReflectionException) {
            return null;
        }
    }

    /**
     * Derives the parameters and the request body of an operation from the
     * handler signature, following the same resolution rules the dependency
     * container uses at runtime
     *
     * @param  array<string, string>  $patterns  Route regex patterns per parameter name.
     * @param  array<string, callable>  $definitions  Definitions registered through Router::inject().
     * @return array{parameters: array, requestBody: ?array}
     */
    private function inputs(
        ReflectionFunctionAbstract $function,
        array $patterns,
        SchemaGenerator $schemas,
        array $definitions,
    ): array {
        ['parameters' => $parameters, 'body' => $body, 'files' => $files] = $this->collectInputs(
            $function,
            $patterns,
            $schemas,
            $definitions,
            [],
            false,
        );

        // The same definition can be consumed by several parameters, and
        // OpenAPI requires entries unique per name and location
        $unique = [];
        foreach ($parameters as $entry) {
            $unique[$entry['name'].' '.$entry['in']] ??= $entry;
        }
        $parameters = array_values($unique);

        $unique = [];
        foreach ($body as $entry) {
            $unique[$entry['name'] ?? $entry['field']] ??= $entry;
        }

        return ['parameters' => $parameters, 'requestBody' => $this->requestBody(array_values($unique), $files)];
    }

    /**
     * Collects the parameters and the body entries a callable reads from the
     * request, recursing into the callables behind its parameters: a #[Depends]
     * marker reads the definition registered through Router::inject(), and an
     * option attribute resolves its value through resolve(), both of which the
     * container calls with arguments of their own that can read the request too
     *
     * @param  array<string, string>  $patterns  Route regex patterns per parameter name.
     * @param  array<string, callable>  $definitions  Definitions registered through Router::inject().
     * @param  array<string>  $stack  Keys of the callables already being expanded, which stops cycles.
     * @param  bool  $nested  Whether the callable is a definition factory or an option resolve() method,
     *                        whose parameters the container resolves by alias or own name only and
     *                        without ever invoking an option attribute declared on them.
     * @return array{parameters: array, body: array, files: bool}
     */
    private function collectInputs(
        ReflectionFunctionAbstract $function,
        array $patterns,
        SchemaGenerator $schemas,
        array $definitions,
        array $stack,
        bool $nested,
    ): array {
        $generator = $nested
            ? null
            : ($function->getAttributes(CallConfigs::class)[0] ?? null)?->newInstance()?->getAliasGenerator();

        $parameters = [];
        $body = [];
        $files = false;

        foreach ($function->getParameters() as $parameter) {
            if ($parameter->isVariadic()) {
                continue;
            }

            if ($parameter->getAttributes(Depends::class) !== []) {
                $name = $schemas->fieldName($parameter, $generator);
                $definition = $definitions[$name] ?? null;
                if (is_callable($definition) && ! in_array('depends:'.$name, $stack, true)) {
                    $factory = $this->reflect($definition);
                    if ($factory !== null) {
                        $collected = $this->collectInputs(
                            $factory,
                            $patterns,
                            $schemas,
                            $definitions,
                            [...$stack, 'depends:'.$name],
                            true,
                        );
                        $parameters = [...$parameters, ...$collected['parameters']];
                        $body = [...$body, ...$collected['body']];
                        $files = $files || $collected['files'];
                    }
                }

                continue;
            }

            $type = $parameter->getType();
            $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;
            if (in_array($typeName, [WP_REST_Request::class, WP_REST_Response::class, Endpoint::class], true)) {
                continue;
            }

            $option = $this->option($parameter);
            // The container never invokes an option attribute declared on a
            // nested callable, so the parameter reads nothing from the request
            if ($nested && $option !== null) {
                continue;
            }

            $name = $option['name'] ?? $schemas->fieldName($parameter, $generator);
            $schema = $schemas->forType($type, $parameter->getAttributes());
            $required = ! $parameter->isDefaultValueAvailable() && ! ($type?->allowsNull() ?? false);

            // A declared default is documented in the schema: it is the value
            // the runtime falls back to when the request holds nothing for the
            // parameter. A null default is already expressed by the nullable
            // type and by the absence from the required list, so it is left out.
            if ($parameter->isDefaultValueAvailable() && $parameter->getDefaultValue() !== null) {
                $schema['default'] = $parameter->getDefaultValue();
            }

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
            } else {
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

            if ($option !== null) {
                $collected = $this->optionInputs($parameter, $patterns, $schemas, $definitions, $stack);
                $parameters = [...$parameters, ...$collected['parameters']];
                $body = [...$body, ...$collected['body']];
                $files = $files || $collected['files'];
            }
        }

        return ['parameters' => $parameters, 'body' => $body, 'files' => $files];
    }

    /**
     * Collects the inputs of the resolve() method behind the option attribute
     * a parameter declares: the container calls resolve() like a definition
     * factory, so the type-hints its own signature declares read from the
     * request too, nested #[Depends] markers included
     *
     * @param  array<string, string>  $patterns  Route regex patterns per parameter name.
     * @param  array<string, callable>  $definitions  Definitions registered through Router::inject().
     * @param  array<string>  $stack  Keys of the callables already being expanded, which stops cycles.
     * @return array{parameters: array, body: array, files: bool}
     */
    private function optionInputs(
        ReflectionParameter $parameter,
        array $patterns,
        SchemaGenerator $schemas,
        array $definitions,
        array $stack,
    ): array {
        foreach ($parameter->getAttributes() as $attribute) {
            $class = $attribute->getName();
            if (! is_subclass_of($class, BaseOption::class) || in_array('option:'.$class, $stack, true)) {
                continue;
            }

            try {
                $resolver = new ReflectionMethod($attribute->newInstance(), 'resolve');
            } catch (Throwable) {
                continue;
            }

            return $this->collectInputs(
                $resolver,
                $patterns,
                $schemas,
                $definitions,
                [...$stack, 'option:'.$class],
                true,
            );
        }

        return ['parameters' => [], 'body' => [], 'files' => false];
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

        $required = in_array(true, array_column($body, 'required'), true);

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
