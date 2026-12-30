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
use Attributes\Strictify\Exceptions\NotFoundException;
use Attributes\Strictify\Exceptions\ValidationException;
use Attributes\Strictify\Fields\Dependency;
use Attributes\Wp\FastEndpoints\Endpoint;
use Attributes\Wp\FastEndpoints\Options\Body;
use Attributes\Wp\FastEndpoints\Options\Json;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Dependencies source handed to attributes-php/strictify's call().
 *
 * strictify asks for a parameter by its field name, handing over its
 * reflection. A #[Depends] point reads the definitions the router registered
 * through inject(), which strictify builds. A parameter carrying an option
 * attribute is left to that attribute, which resolves the value from the
 * request source it stands for. Any other parameter is answered with the
 * WordPress resources or the request payload. Anything the container doesn't
 * hold is a NotFoundException, which leaves the parameter to strictify: its
 * default value, its constraints and its own field errors.
 *
 * Values are handed over untouched: the run is loose, so strictify coerces a
 * request value to the type-hint, which is what WordPress' string values need.
 * A handler that wants exact matches declares #[CallConfigs(strict: true)].
 *
 * @author André Gil <andre_gil22@hotmail.com>
 */
class LazyLoadParameters extends Container
{
    private ?int $bodyParameterCount = null;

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
     * @return mixed The value of the parameter.
     *
     * @throws ValidationException - If the parameter value cannot be built
     * @throws NotFoundException - If the request holds no value for the parameter
     */
    public function get(string|int $id, ReflectionProperty|ReflectionParameter $reflection): mixed
    {
        // A #[Depends] point reads the definition registered for it, which
        // strictify builds and files for the run
        if ($reflection->getAttributes(Depends::class) !== []) {
            return parent::get($id, $reflection);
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

            throw new NotFoundException(sprintf('No definition for "%s".', $id));
        }

        // A model resolves the properties its payload leaves empty from this
        // container. Their absence is not an error: strictify falls back to
        // the declared default and then to its own required-field error.
        if (! $reflection instanceof ReflectionParameter || ! is_string($id)) {
            throw new NotFoundException(sprintf('No definition for "%s".', $id));
        }

        return $this->resolveParameter($id, $reflection);
    }

    /**
     * @throws ValidationException - If the parameter value cannot be built
     * @throws NotFoundException - If the request holds no value for the parameter
     */
    protected function resolveParameter(string $fieldName, ReflectionParameter $parameter): mixed
    {
        $type = $parameter->getType();
        $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;

        if ($typeName === WP_REST_Request::class) {
            return $this->providedParameters['request'];
        }

        if ($typeName === WP_REST_Response::class && isset($this->providedParameters['response'])) {
            return $this->providedParameters['response'];
        }

        if ($typeName === Endpoint::class && isset($this->providedParameters['endpoint'])) {
            return $this->providedParameters['endpoint'];
        }

        return $this->resolvePayload($fieldName, $parameter);
    }

    /**
     * Resolves a parameter from the request payload.
     *
     * Built-in type-hints read the single entry named after the parameter, in
     * the url or in the query parameters by default. Class type-hints take the
     * whole payload, or their named entry when the handler declares multiple
     * body parameters, which strictify hydrates when it's a BaseModel.
     *
     * @return mixed The raw payload of the parameter.
     *
     * @throws ValidationException - If the parameter type-hint cannot be hydrated
     * @throws NotFoundException - If the request holds no value for the parameter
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

        if (! $this->hasClassType($parameter)) {
            throw new NotFoundException(sprintf('No definition for "%s".', $fieldName));
        }

        $allParams = $this->getJsonOrBodyParams($request);
        if ($allParams === [] && $parameter->isDefaultValueAvailable()) {
            throw new NotFoundException(sprintf('No definition for "%s".', $fieldName));
        }

        // A class strictify can't hydrate would only reach the handler as a
        // raw array and make the engine raise a TypeError on a library line.
        if (! $this->isHydratable($parameter)) {
            throw new ValidationException([
                $fieldName => [
                    "Unable to hydrate $fieldName: the type-hint must declare at least one direct BaseModel arm",
                ],
            ]);
        }

        if ($this->hasMultipleBodyParameters($parameter)) {
            if (! array_key_exists($fieldName, $allParams)) {
                throw new NotFoundException(sprintf('No definition for "%s".', $fieldName));
            }

            return $allParams[$fieldName];
        }

        return $allParams;
    }

    /**
     * Whether the parameter type-hint declares at least one direct BaseModel
     * arm that strictify can hydrate. Intersection members are not union arms.
     */
    protected function isHydratable(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        if ($type instanceof ReflectionNamedType) {
            return $this->isBaseModel($type);
        }

        if (! $type instanceof ReflectionUnionType) {
            return false;
        }

        $models = 0;
        foreach ($type->getTypes() as $arm) {
            if (! $arm instanceof ReflectionNamedType || $arm->isBuiltin()) {
                continue;
            }

            if ($this->isBaseModel($arm)) {
                $models++;
            }
        }

        return $models > 0;
    }

    private function isBaseModel(ReflectionNamedType $type): bool
    {
        return is_subclass_of($type->getName(), BaseModel::class);
    }

    /**
     * Whether the parameter reads a single payload entry, which is the case for
     * built-in type-hints. Class type-hints read the body payload instead.
     */
    protected function hasBuiltinType(ReflectionParameter $parameter): bool
    {
        return $this->hasBuiltinArm($parameter->getType());
    }

    private function hasBuiltinArm(?ReflectionType $type): bool
    {
        if ($type === null) {
            return false;
        }

        if ($type instanceof ReflectionNamedType) {
            return $type->isBuiltin();
        }

        if (! $type instanceof ReflectionUnionType && ! $type instanceof ReflectionIntersectionType) {
            return false;
        }

        foreach ($type->getTypes() as $arm) {
            if ($this->hasBuiltinArm($arm)) {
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
        return $this->classTypeNames($parameter->getType());
    }

    private function classTypeNames(?ReflectionType $type): array
    {
        if ($type === null) {
            return [];
        }

        if ($type instanceof ReflectionNamedType) {
            return $type->isBuiltin() ? [] : [$type->getName()];
        }

        if (! $type instanceof ReflectionUnionType && ! $type instanceof ReflectionIntersectionType) {
            return [];
        }

        $classNames = [];
        foreach ($type->getTypes() as $arm) {
            $classNames = [...$classNames, ...$this->classTypeNames($arm)];
        }

        return $classNames;
    }

    private function hasMultipleBodyParameters(ReflectionParameter $parameter): bool
    {
        if ($this->bodyParameterCount === null) {
            $this->bodyParameterCount = 0;

            foreach ($parameter->getDeclaringFunction()->getParameters() as $candidate) {
                if ($this->isBodyParameter($candidate)) {
                    $this->bodyParameterCount++;
                }
            }
        }

        return $this->bodyParameterCount > 1;
    }

    private function isBodyParameter(ReflectionParameter $parameter): bool
    {
        if ($parameter->isVariadic() || $parameter->getAttributes(Depends::class) !== []) {
            return false;
        }

        $type = $parameter->getType();
        if (
            $type instanceof ReflectionNamedType
            && in_array($type->getName(), [WP_REST_Request::class, WP_REST_Response::class, Endpoint::class], true)
        ) {
            return false;
        }

        foreach ($parameter->getAttributes() as $attribute) {
            $name = $attribute->getName();
            if (! is_subclass_of($name, Dependency::class)) {
                continue;
            }

            if (! is_a($name, Body::class, true) && ! is_a($name, Json::class, true)) {
                return false;
            }

            $arguments = $attribute->getArguments();

            return ($arguments[0] ?? $arguments['name'] ?? null) !== null;
        }

        return $this->hasClassType($parameter);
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
