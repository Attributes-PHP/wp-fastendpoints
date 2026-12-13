<?php

/**
 * Holds a lazy-loading strictify Container that resolves endpoint and
 * middleware parameters on demand, as consumed by strictify's call()
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\DI;

use Attributes\Strictify\BaseModel;
use Attributes\Strictify\CallConfigs;
use Attributes\Strictify\Container;
use Attributes\Strictify\Exceptions\NotFoundException;
use Attributes\Strictify\Exceptions\ValidationException;
use Attributes\Strictify\Fields\Alias;
use Attributes\Strictify\Internal\CaseConvert;
use Attributes\Wp\FastEndpoints\Endpoint;
use Attributes\Wp\FastEndpoints\Options\From;
use Attributes\Wp\FastEndpoints\Options\Inject;
use ReflectionAttribute;
use ReflectionFunctionAbstract;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionUnionType;
use WP_REST_Request;
use WP_REST_Response;

use function Attributes\Strictify\validate;

/**
 * Lazy-loading parameters container.
 *
 * strictify's call() accepts a Container as its dependencies source and
 * asks it for each parameter by field name (or position), handing over the
 * parameter's reflection — so every parameter is only resolved when it is
 * actually requested, and the #[Inject], #[From] and #[Alias] attributes of
 * the declaration drive the resolution.
 *
 * @author André Gil <andre_gil22@hotmail.com>
 */
class LazyLoadParameters extends Container
{
    /**
     * Parameters already resolved, indexed by parameter name
     *
     * @var array<string, mixed>
     */
    protected array $resolved = [];

    public function __construct(
        protected array $providedParameters,
        protected ReflectionFunctionAbstract $reflection,
        protected Invoker $invoker,
    ) {
        parent::__construct();
    }

    /**
     * Resolves the definition behind $id. Model parameters receive their raw
     * payload so strictify's call() can hydrate them; every other parameter
     * receives its coerced value. A parameter with no value at all throws
     * NotFoundException, letting call() apply the declared default or report
     * the parameter as required.
     *
     * @throws NotFoundException - When the parameter has no value available
     */
    public function get(string|int $id, ReflectionParameter|ReflectionProperty $reflection): mixed
    {
        if (! $reflection instanceof ReflectionParameter) {
            throw new NotFoundException(sprintf('No definition for "%s".', $id));
        }

        // Static resources resolve by type, whatever the parameter is named
        $type = $reflection->getType();
        $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;

        if ($typeName === WP_REST_Request::class) {
            return $this->providedParameters['request'];
        }

        if ($typeName === WP_REST_Response::class && isset($this->providedParameters['response'])) {
            return $this->providedParameters['response'];
        }

        if ($typeName === Endpoint::class) {
            return $this->providedParameters['endpoint'];
        }

        $name = $reflection->getName();
        if (array_key_exists($name, $this->resolved)) {
            if ($this->resolved[$name] instanceof NotFoundException) {
                throw $this->resolved[$name];
            }

            return $this->resolved[$name];
        }

        try {
            return $this->resolved[$name] = $this->resolveParameter($reflection, $id);
        } catch (NotFoundException $e) {
            throw $this->resolved[$name] = $e;
        }
    }

    /**
     * Resolves a single handler parameter from the request.
     *
     * @throws NotFoundException - When the parameter has no value available
     */
    protected function resolveParameter(ReflectionParameter $parameter, string|int $id): mixed
    {
        $request = $this->providedParameters['request'];
        $type = $parameter->getType();

        $injectAttributes = $parameter->getAttributes(Inject::class);
        if ($injectAttributes !== []) {
            return $this->invoker->resolveInjectable(
                $injectAttributes[0]->newInstance(),
                $parameter,
                $this->providedParameters,
            );
        }

        $fromParams = $this->getFromParams($parameter, $request);
        $classArm = $this->getClassArm($type);

        if ($classArm === null || $type instanceof ReflectionUnionType) {
            $arms = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
            foreach ($arms as $arm) {
                if ($arm !== null && ! ($arm instanceof ReflectionNamedType && $arm->isBuiltin())) {
                    continue;
                }

                $source = $fromParams;
                if ($source === null) {
                    $value = $this->findInUrlOrQueryParams($request, $this->getLookupKeys($parameter, $id));
                    if ($value['found']) {
                        return $arm instanceof ReflectionNamedType
                            ? $this->coerce($value['value'], $arm)
                            : $value['value'];
                    }

                    continue;
                }

                foreach ($this->getLookupKeys($parameter, $id) as $key) {
                    if (array_key_exists($key, $source)) {
                        return $arm instanceof ReflectionNamedType ? $this->coerce($source[$key], $arm) : $source[$key];
                    }
                }
            }
        }

        if ($classArm !== null) {
            $raw = $fromParams ?? $this->getJsonOrBodyParams($request);

            if ($type instanceof ReflectionUnionType && is_subclass_of($classArm, BaseModel::class)) {
                // strictify's call() cannot deliver a model instance to a
                // scalar|BaseModel union parameter, so hydrate it here. The
                // scalar arms were already tried above.
                try {
                    return validate((array) $raw, new $classArm);
                } catch (ValidationException $e) {
                    $errors = [];
                    foreach ($e->getErrors() as $path => $messages) {
                        $errors[$parameter->getName().'.'.$path] = $messages;
                    }

                    throw new ValidationException($errors);
                }
            }

            // A class-typed parameter (a BaseModel or a union of classes) gets
            // the raw payload, which strictify's call() hydrates or type-checks
            return $raw;
        }

        throw new NotFoundException(sprintf('No definition for "%s".', $parameter->getName()));
    }

    /**
     * Whether any parameter mixes builtin arms with a BaseModel arm, a shape
     * strictify's call() cannot deliver a model instance for.
     */
    public function hasScalarModelUnion(): bool
    {
        foreach ($this->reflection->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (! $type instanceof ReflectionUnionType) {
                continue;
            }

            $builtin = false;
            $model = false;
            foreach ($type->getTypes() as $arm) {
                if (! $arm instanceof ReflectionNamedType) {
                    continue;
                }

                if ($arm->isBuiltin()) {
                    $builtin = true;
                } elseif (is_subclass_of($arm->getName(), BaseModel::class)) {
                    $model = true;
                }
            }

            if ($builtin && $model) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves every parameter and invokes the callable directly. Used for
     * handlers with a scalar|BaseModel union parameter, which call() cannot
     * deliver a model instance for.
     *
     * @throws ValidationException - If a required parameter has no value
     */
    public function invoke(): mixed
    {
        $arguments = [];
        foreach ($this->reflection->getParameters() as $parameter) {
            try {
                $arguments[] = $this->get($this->generatedName($parameter), $parameter);
            } catch (NotFoundException) {
                if ($parameter->isDefaultValueAvailable()) {
                    $arguments[] = $parameter->getDefaultValue();
                } else {
                    throw new ValidationException([$parameter->getName() => ['Field is required']]);
                }
            }
        }

        return $this->reflection->invokeArgs($arguments);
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
     * The keys used to look up a parameter value: the field name strictify's
     * call() derived for the parameter (its #[Alias] or the #[CallConfigs]
     * aliasGenerator of the callable) first, then the parameter's own #[Alias]
     * and name.
     *
     * @return array<string>
     */
    protected function getLookupKeys(ReflectionParameter $parameter, string|int $id): array
    {
        $keys = [];
        if (is_string($id)) {
            $keys[] = $id;
        }

        $aliasAttributes = $parameter->getAttributes(Alias::class);
        if ($aliasAttributes !== []) {
            $keys[] = $aliasAttributes[0]->newInstance()->name;
        }

        $keys[] = $parameter->getName();

        return array_values(array_unique($keys));
    }

    /**
     * The field name the #[CallConfigs] aliasGenerator of the callable derives
     * from the parameter name, mirroring how strictify's call() names it.
     */
    protected function generatedName(ReflectionParameter $parameter): string
    {
        $name = $parameter->getName();
        $attributes = $this->reflection->getAttributes(CallConfigs::class);
        if ($attributes === []) {
            return $name;
        }

        $generator = $attributes[0]->newInstance()->getAliasGenerator();
        if ($generator === null) {
            return $name;
        }

        return match ($generator) {
            'snake' => CaseConvert::snake($name),
            'camel' => CaseConvert::camel($name),
            'pascal' => CaseConvert::pascal($name),
            'kebab' => CaseConvert::kebab($name),
        };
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
     * Finds a parameter value in the URL params first, then in the query params.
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
