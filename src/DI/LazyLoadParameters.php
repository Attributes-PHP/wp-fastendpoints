<?php

/**
 * Holds a lazy-loading parameter container that resolves endpoint and
 * middleware parameters on demand, as consumed by strictify's call()
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\DI;

use ArrayAccess;
use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Exceptions\ValidationException;
use Attributes\Strictify\Fields\Alias;
use Attributes\Strictify\Fields\Constraint;
use Attributes\Strictify\Fields\Dict;
use Attributes\Strictify\Fields\ErrorMessage;
use Attributes\Strictify\Fields\Field;
use Attributes\Strictify\Fields\Intersection;
use Attributes\Strictify\Fields\Sensitive;
use Attributes\Strictify\Fields\Sequence;
use Attributes\Strictify\Fields\Union;
use Attributes\Strictify\Internal\ErrorMessages;
use Attributes\Wp\FastEndpoints\Endpoint;
use Attributes\Wp\FastEndpoints\Options\From;
use Attributes\Wp\FastEndpoints\Options\Inject;
use LogicException;
use ReflectionAttribute;
use ReflectionFunctionAbstract;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use WP_REST_Request;
use WP_REST_Response;

use function Attributes\Strictify\validate;

/**
 * Lazy-loading parameters container.
 *
 * strictify's call() accepts an ArrayAccess container as its dependencies
 * source, so each handler parameter is only resolved (and validated) when
 * it is actually requested by name.
 *
 * @author André Gil <andre_gil22@hotmail.com>
 */
class LazyLoadParameters implements ArrayAccess
{
    /**
     * Field attributes that are not value constraints
     */
    private const NON_CONSTRAINT_FIELDS = [
        Alias::class,
        Sensitive::class,
        Sequence::class,
        Dict::class,
        Union::class,
        Intersection::class,
        ErrorMessage::class,
    ];

    /**
     * Parameters already resolved, indexed by parameter name
     *
     * @var array<string, mixed>
     */
    protected array $resolved = [];

    public function __construct(
        protected ReflectionFunctionAbstract $reflection,
        protected array $providedParameters,
        protected Invoker $invoker,
    ) {}

    /**
     * Extracts the raw payload of pure BaseModel parameters, which strictify's
     * call() hydrates from the $params array. Injected models are resolved
     * eagerly and passed as their dictionary.
     */
    public function getModelParams(): array
    {
        $request = $this->providedParameters['request'];
        $params = [];
        foreach ($this->reflection->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }
            if (! is_subclass_of($type->getName(), BaseModel::class)) {
                continue;
            }

            $injectAttributes = $parameter->getAttributes(Inject::class);
            if ($injectAttributes !== []) {
                $value = $this->invoker->resolveInjectable(
                    $injectAttributes[0]->newInstance(),
                    $parameter,
                    $this->providedParameters,
                );
                if ($value instanceof BaseModel) {
                    $params = $value->toDict(useAlias: true);
                }

                continue;
            }

            $params = (array) ($this->getFromParams($parameter, $request) ?? $this->getJsonOrBodyParams($request));
        }

        return $params;
    }

    public function offsetExists(mixed $offset): bool
    {
        return is_string($offset) && $this->getParameter($offset) !== null;
    }

    public function offsetGet(mixed $offset): mixed
    {
        if (! is_string($offset) || ($parameter = $this->getParameter($offset)) === null) {
            return null;
        }

        return $this->resolved[$offset] ??= $this->resolveParameter($parameter);
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('LazyLoadParameters is read-only');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('LazyLoadParameters is read-only');
    }

    protected function getParameter(string $name): ?ReflectionParameter
    {
        foreach ($this->reflection->getParameters() as $parameter) {
            if ($parameter->getName() === $name) {
                return $parameter;
            }
        }

        return null;
    }

    /**
     * Resolves a single handler parameter.
     *
     * @throws ValidationException - If the parameter is missing or invalid
     */
    protected function resolveParameter(ReflectionParameter $parameter): mixed
    {
        $request = $this->providedParameters['request'];
        $name = $parameter->getName();
        $type = $parameter->getType();
        $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;

        if ($typeName === WP_REST_Request::class) {
            return $request;
        }

        if ($typeName === WP_REST_Response::class && isset($this->providedParameters['response'])) {
            return $this->providedParameters['response'];
        }

        if ($typeName === Endpoint::class) {
            return $this->providedParameters['endpoint'];
        }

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
                    return validate((array) $raw, new $classArm);
                } catch (ValidationException $e) {
                    $prefix = $type instanceof ReflectionUnionType ? $name.'.' : '';
                    $errors = [];
                    foreach ($e->getErrors() as $path => $messages) {
                        $errors[$prefix.$path] = $messages;
                    }

                    throw new ValidationException($errors);
                }
            }

            return $raw;
        }

        if (! $found) {
            if ($parameter->isDefaultValueAvailable()) {
                return $parameter->getDefaultValue();
            }

            throw new ValidationException([$name => ["Missing required argument '$name'"]]);
        }

        $value = $coercionType !== null ? $this->coerce($raw, $coercionType) : $raw;
        $this->validateConstraints($parameter, $value);

        return $value;
    }

    /**
     * Runs the constraint attributes declared on the parameter (e.g. #[Positive])
     *
     * @throws ValidationException - If any constraint fails
     */
    protected function validateConstraints(ReflectionParameter $parameter, mixed $value): void
    {
        if ($value === null) {
            return;
        }

        $errors = [];
        foreach ($parameter->getAttributes() as $attribute) {
            if (in_array($attribute->getName(), self::NON_CONSTRAINT_FIELDS, true)) {
                continue;
            }

            $constraint = $attribute->newInstance();
            if (! $constraint instanceof Field || ! method_exists($constraint, 'validate')) {
                continue;
            }

            if ($constraint->validate($value)) {
                continue;
            }

            if ($constraint instanceof Constraint) {
                ErrorMessages::addCustomMessage(
                    $constraint->message(),
                    null,
                    $parameter->getName(),
                    null,
                    $value,
                    $errors,
                );
            } else {
                [$key, $expected] = $constraint->error($value);
                ErrorMessages::addFieldError($key, null, $parameter->getName(), null, $value, $errors, $expected);
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }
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
