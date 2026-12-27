<?php

/**
 * Holds the dependencies container that resolves the parameters of an endpoint
 * or middleware from the current request
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\DI;

use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Container;
use Attributes\Strictify\Depends;
use Attributes\Strictify\Exceptions\ValidationException;
use Attributes\Strictify\Fields\Dependency;
use Attributes\Wp\FastEndpoints\Endpoint;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionUnionType;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Dependencies source handed to attributes-php/strictify's call().
 *
 * strictify asks whether the container holds a value for a parameter through
 * has(), handing over its reflection, and only reads it through get() when it
 * does. A #[Depends] point reads the definitions the router registered
 * through inject(), which strictify builds. A parameter carrying an option
 * attribute is left to that attribute, which resolves the value from the
 * request source it stands for. Any other parameter is answered with the
 * WordPress resources or the request payload. A parameter the container
 * cannot answer is left to strictify: its default value, its constraints and
 * its own field errors.
 *
 * Values are handed over untouched: the run is loose, so strictify coerces a
 * request value to the type-hint, which is what WordPress' string values need.
 * A handler that wants exact matches declares #[CallConfigs(strict: true)].
 *
 * @author André Gil <andre_gil22@hotmail.com>
 */
class LazyLoadParameters extends Container
{
    /**
     * @param  array{request: WP_REST_Request, response?: WP_REST_Response, endpoint?: Endpoint}  $providedParameters  Known dependencies.
     * @param  array<string, callable>  $definitions  Definitions registered through Router::inject().
     */
    public function __construct(
        protected array $providedParameters,
        array $definitions = [],
    ) {
        parent::__construct($definitions);
    }

    /**
     * @param  string|int  $id  The field name the parameter reads its value from.
     * @param  ReflectionParameter|ReflectionProperty  $reflection  The declaration being resolved.
     * @return bool Whether the container holds a value for the parameter.
     *
     * @throws ValidationException - If an option attribute sits on a class type-hint it cannot build
     */
    public function has(string|int $id, ReflectionProperty|ReflectionParameter $reflection): bool
    {
        // A #[Depends] point reads the definition registered for it
        if ($reflection->getAttributes(Depends::class) !== []) {
            return parent::has($id, $reflection);
        }

        // An option attribute resolves the value of the parameter itself
        foreach ($reflection->getAttributes() as $attribute) {
            $name = $attribute->getName();
            if (! is_subclass_of($name, Dependency::class)) {
                continue;
            }

            // strictify hands the value an option resolves to the parameter as
            // it is, without hydration. An option reads a single entry, so a
            // class type-hint it cannot build is a declaration error: dropping
            // the option lets the payload hydrate the parameter instead.
            if ($reflection instanceof ReflectionParameter && $this->hasClassType($reflection)) {
                throw new ValidationException([
                    is_string($id) ? $id : $reflection->getName() => [
                        'Option attributes read a single entry of the request into a built-in type-hint. '
                            .'Drop the option attribute to hydrate the parameter from the request payload.',
                    ],
                ]);
            }

            return false;
        }

        // A model resolves the properties its payload leaves empty from this
        // container. Their absence is not an error: strictify falls back to
        // the declared default and then to its own required-field error.
        if (! $reflection instanceof ReflectionParameter || ! is_string($id)) {
            return false;
        }

        return $this->canResolveParameter($id, $reflection);
    }

    /**
     * @param  string|int  $id  The field name the parameter reads its value from.
     * @param  ReflectionParameter|ReflectionProperty  $reflection  The declaration being resolved.
     * @return mixed The value of the parameter.
     *
     * @throws ValidationException - If the parameter value cannot be built
     */
    public function get(string|int $id, ReflectionProperty|ReflectionParameter $reflection): mixed
    {
        // A #[Depends] point reads the definition registered for it, which
        // strictify builds and files for the run
        if ($reflection->getAttributes(Depends::class) !== []) {
            return parent::get($id, $reflection);
        }

        // has() confirmed the container holds a value for this parameter
        return $this->resolveParameter($id, $reflection);
    }

    /**
     * Whether the container holds a value for the parameter: a WordPress
     * resource it was given, or an entry of the request payload.
     */
    protected function canResolveParameter(string $fieldName, ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();
        $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;

        if ($typeName === WP_REST_Request::class) {
            return isset($this->providedParameters['request']);
        }

        if ($typeName === WP_REST_Response::class) {
            return isset($this->providedParameters['response']);
        }

        if ($typeName === Endpoint::class) {
            return isset($this->providedParameters['endpoint']);
        }

        return $this->canResolvePayload($fieldName, $parameter);
    }

    /**
     * Whether the request payload holds a value for the parameter.
     *
     * Built-in type-hints read the single entry named after the parameter, in
     * the url or in the query parameters by default. Class type-hints take the
     * whole payload instead, which strictify hydrates when it's a BaseModel.
     */
    protected function canResolvePayload(string $fieldName, ReflectionParameter $parameter): bool
    {
        $request = $this->providedParameters['request'];

        if (! $parameter->hasType() || $this->hasBuiltinType($parameter)) {
            $allParams = $this->getUrlOrQueryParams($request);
            if (array_key_exists($fieldName, $allParams)) {
                return true;
            }
        }

        if (! $this->hasClassType($parameter)) {
            return false;
        }

        $allParams = $this->getJsonOrBodyParams($request);
        if ($allParams === [] && $parameter->isDefaultValueAvailable()) {
            return false;
        }

        return true;
    }

    /**
     * @throws ValidationException - If the parameter value cannot be built
     */
    protected function resolveParameter(string $fieldName, ReflectionParameter $parameter): mixed
    {
        $type = $parameter->getType();
        $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;

        if ($typeName === WP_REST_Request::class) {
            return $this->providedParameters['request'];
        }

        if ($typeName === WP_REST_Response::class) {
            return $this->providedParameters['response'];
        }

        if ($typeName === Endpoint::class) {
            return $this->providedParameters['endpoint'];
        }

        return $this->resolvePayload($fieldName, $parameter);
    }

    /**
     * Resolves a parameter from the request payload.
     *
     * Built-in type-hints read the single entry named after the parameter, in
     * the url or in the query parameters by default. Class type-hints take the
     * whole payload instead, which strictify hydrates when it's a BaseModel.
     *
     * @return mixed The raw payload of the parameter.
     *
     * @throws ValidationException - If the parameter type-hint cannot be hydrated
     */
    protected function resolvePayload(string $fieldName, ReflectionParameter $parameter): mixed
    {
        $request = $this->providedParameters['request'];

        if (! $parameter->hasType() || $this->hasBuiltinType($parameter)) {
            $allParams = $this->getUrlOrQueryParams($request);
            if (array_key_exists($fieldName, $allParams)) {
                return $allParams[$fieldName];
            }
        }

        $allParams = $this->getJsonOrBodyParams($request);

        // A class strictify can't hydrate would only reach the handler as a
        // raw array and make the engine raise a TypeError on a library line.
        if (! $this->isHydratable($parameter)) {
            throw new ValidationException([
                $fieldName => ["Unable to hydrate $fieldName: class type-hints must extend ".BaseModel::class],
            ]);
        }

        return $allParams;
    }

    /**
     * Whether the parameter type-hint names a BaseModel. A class that does not
     * exist is reported by strictify itself, before the value is resolved.
     */
    protected function isHydratable(ReflectionParameter $parameter): bool
    {
        foreach ($this->getClassTypeNames($parameter) as $className) {
            if (is_subclass_of($className, BaseModel::class)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the parameter reads a single payload entry, which is the case for
     * built-in type-hints. Class type-hints read the whole payload instead.
     */
    protected function hasBuiltinType(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();
        if ($type === null) {
            return false;
        }

        $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        foreach ($types as $armType) {
            if ($armType instanceof ReflectionNamedType && $armType->isBuiltin()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the parameter accepts a custom class, e.g. a BaseModel.
     */
    protected function hasClassType(ReflectionParameter $parameter): bool
    {
        return $this->getClassTypeNames($parameter) !== [];
    }

    /**
     * The class names of the parameter type-hint, in declaration order.
     *
     * @return array<string>
     */
    protected function getClassTypeNames(ReflectionParameter $parameter): array
    {
        $type = $parameter->getType();
        if ($type === null) {
            return [];
        }

        $classNames = [];
        $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        foreach ($types as $armType) {
            if ($armType instanceof ReflectionNamedType && ! $armType->isBuiltin()) {
                $classNames[] = $armType->getName();
            }
        }

        return $classNames;
    }

    /**
     * Retrieves the url parameters first, then the query parameters.
     */
    protected function getUrlOrQueryParams(WP_REST_Request $request): array
    {
        return $request->get_url_params() + $request->get_query_params();
    }

    /**
     * Retrieves the JSON payload, or the body parameters for non JSON requests.
     */
    protected function getJsonOrBodyParams(WP_REST_Request $request): array
    {
        $allParams = $request->is_json_content_type()
            ? $request->get_json_params()
            : $request->get_body_params();

        return $allParams ?: [];
    }
}
