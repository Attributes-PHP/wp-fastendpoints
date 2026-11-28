<?php

/**
 * Holds a dependency injection invoker that resolves endpoint and middleware
 * parameters per request, validating them with attributes-php/strictify
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\DI;

use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Exceptions\ValidationException;
use Attributes\Strictify\Fields\Alias;
use Attributes\Wp\FastEndpoints\Endpoint;
use Attributes\Wp\FastEndpoints\Options\From;
use Attributes\Wp\FastEndpoints\Options\Inject;
use ReflectionAttribute;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use RuntimeException;
use WP_REST_Request;
use WP_REST_Response;

use function Attributes\Strictify\validate;

/**
 * Dependency injection invoker.
 *
 * Resolves callable parameters from the current WP_REST_Request (using the
 * From option attributes when present), injects statically typed resources
 * (request, response, endpoint) and #[Inject] injectables, coerces built-in
 * types and hydrates BaseModel parameters via strictify.
 *
 * @author André Gil <andre_gil22@hotmail.com>
 */
class Invoker
{
    protected array $injectables = [];

    protected array $resolvedInjectables = [];

    protected array $callStack = [];

    public function setInjectables(array $injectables): void
    {
        $this->injectables = array_merge($this->injectables, $injectables);
    }

    /**
     * @throws ValidationException - If any of the provided parameters are invalid
     * @throws RuntimeException - If an injectable cannot be resolved
     */
    public function call(callable $handler, array $providedParameters): mixed
    {
        $request = $providedParameters['request'];
        $endpoint = $providedParameters['endpoint'];
        $reflection = new ReflectionFunction(\Closure::fromCallable($handler));

        $args = [];
        $errors = [];

        foreach ($reflection->getParameters() as $parameter) {
            $name = $parameter->getName();
            $type = $parameter->getType();
            $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;

            if ($typeName === WP_REST_Request::class) {
                $args[] = $request;

                continue;
            }

            if ($typeName === WP_REST_Response::class && isset($providedParameters['response'])) {
                $args[] = $providedParameters['response'];

                continue;
            }

            if ($typeName === Endpoint::class) {
                $args[] = $endpoint;

                continue;
            }

            $injectAttributes = $parameter->getAttributes(Inject::class);
            if ($injectAttributes !== []) {
                $args[] = $this->resolveInjectable(
                    $injectAttributes[0]->newInstance(),
                    $parameter,
                    $providedParameters,
                );

                continue;
            }

            $fromParams = $this->getFromParams($parameter, $request);
            $classArm = $this->getClassArm($type);
            $found = false;
            $raw = null;
            $coercionType = null;

            if ($classArm === null || $type instanceof ReflectionUnionType) {
                $arms = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
                foreach ($arms as $arm) {
                    if ($arm !== null && ! ($arm instanceof ReflectionNamedType && $arm->isBuiltin())) {
                        continue;
                    }

                    $coercionType = $arm instanceof ReflectionNamedType ? $arm : $coercionType;
                    $source = $fromParams ?? null;
                    if ($source === null) {
                        $value = $this->findInUrlOrQueryParams($request, $this->getLookupKeys($parameter));
                        if ($value['found']) {
                            $found = true;
                            $raw = $value['value'];

                            break;
                        }

                        continue;
                    }

                    foreach ($this->getLookupKeys($parameter) as $key) {
                        if (array_key_exists($key, $source)) {
                            $found = true;
                            $raw = $source[$key];

                            break 2;
                        }
                    }
                }
            }

            if (! $found && $classArm !== null) {
                $raw = $fromParams ?? $this->getJsonOrBodyParams($request);

                if (is_subclass_of($classArm, BaseModel::class)) {
                    try {
                        $args[] = validate((array) $raw, new $classArm);
                    } catch (ValidationException $e) {
                        foreach ($e->getErrors() as $path => $messages) {
                            $errors[($type instanceof ReflectionUnionType ? $name.'.' : '').$path] = $messages;
                        }
                        $args[] = null;
                    }

                    continue;
                }

                $args[] = $raw;

                continue;
            }

            if (! $found) {
                if ($parameter->isDefaultValueAvailable()) {
                    $args[] = $parameter->getDefaultValue();
                } else {
                    $errors[$name][] = "Missing required argument '$name'";
                    $args[] = null;
                }

                continue;
            }

            $args[] = $coercionType !== null ? $this->coerce($raw, $coercionType) : $raw;
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $reflection->invokeArgs($args);
    }

    protected function resolveInjectable(
        Inject $inject,
        ReflectionParameter $parameter,
        array $providedParameters,
    ): mixed {
        $name = $inject->getName() ?: $parameter->getName();

        if (isset($this->resolvedInjectables[$name])) {
            return $this->resolvedInjectables[$name];
        }

        $endpoint = $providedParameters['endpoint'];

        if (! isset($this->injectables[$name]) && ! is_callable($name)) {
            throw new RuntimeException(sprintf(
                'Injectable not found for parameter %s in route %s',
                $parameter->getName(),
                $endpoint->getFullRoute(),
            ));
        }

        $injectable = $this->injectables[$name] ?? $name;

        if (! is_callable($injectable)) {
            return $this->resolvedInjectables[$name] = $injectable;
        }

        if (isset($this->callStack[$name])) {
            throw new RuntimeException(sprintf('Infinite injectables loop in route %s', $endpoint->getFullRoute()));
        }

        $this->callStack[$name] = true;
        $result = $this->call($injectable, $providedParameters);
        unset($this->callStack[$name]);

        return $this->resolvedInjectables[$name] = $result;
    }

    protected function getClassArm(?\ReflectionType $type): ?string
    {
        $arms = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        foreach ($arms as $arm) {
            if ($arm instanceof ReflectionNamedType && ! $arm->isBuiltin()) {
                return $arm->getName();
            }
        }

        return null;
    }

    /**
     * The keys used to look up a parameter value: the #[Alias] name first,
     * then the parameter name itself.
     *
     * @return array<string>
     */
    protected function getLookupKeys(ReflectionParameter $parameter): array
    {
        $keys = [$parameter->getName()];
        $aliasAttributes = $parameter->getAttributes(Alias::class);
        if ($aliasAttributes !== []) {
            array_unshift($keys, $aliasAttributes[0]->newInstance()->name);
        }

        return array_values(array_unique($keys));
    }

    protected function getFromParams(ReflectionParameter $parameter, WP_REST_Request $request): ?array
    {
        $allFrom = $parameter->getAttributes(From::class, ReflectionAttribute::IS_INSTANCEOF);
        if ($allFrom === []) {
            return null;
        }

        $allParams = [];
        foreach ($allFrom as $from) {
            $allParams = array_merge($from->newInstance()->getParams($request), $allParams);
        }

        return $allParams;
    }

    /**
     * Finds a parameter value in the URL params first, then in the query
     * params, then in both merged together.
     *
     * @param  array<string>  $keys
     * @return array{found: bool, value: mixed}
     */
    protected function findInUrlOrQueryParams(WP_REST_Request $request, array $keys): array
    {
        $urlParams = null;
        $queryParams = null;
        foreach ($keys as $key) {
            $urlParams ??= $request->get_url_params();
            if (array_key_exists($key, $urlParams)) {
                return ['found' => true, 'value' => $urlParams[$key]];
            }

            $queryParams ??= $request->get_query_params();
            if (array_key_exists($key, $queryParams)) {
                return ['found' => true, 'value' => $queryParams[$key]];
            }
        }

        $urlParams ??= $request->get_url_params();
        $queryParams ??= $request->get_query_params();
        foreach ($keys as $key) {
            if (array_key_exists($key, $urlParams + $queryParams)) {
                return ['found' => true, 'value' => ($urlParams + $queryParams)[$key]];
            }
        }

        return ['found' => false, 'value' => null];
    }

    protected function getJsonOrBodyParams(WP_REST_Request $request): array
    {
        $allParams = $request->is_json_content_type()
            ? $request->get_json_params()
            : $request->get_body_params();

        return $allParams ?: [];
    }

    protected function coerce(mixed $value, ReflectionNamedType $type): mixed
    {
        $name = $type->getName();

        if ($name === 'array' || $name === 'object') {
            if (is_array($value) || is_object($value)) {
                return $value;
            }

            return explode(',', (string) $value);
        }

        if (! is_scalar($value)) {
            return $value;
        }

        return match ($name) {
            'int' => is_numeric($value) ? (int) (float) $value : $value,
            'float' => is_numeric($value) ? (float) $value : $value,
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $value,
            'string' => (string) $value,
            default => $value,
        };
    }
}
