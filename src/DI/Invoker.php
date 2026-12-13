<?php

/**
 * Holds a dependency injection invoker that resolves endpoint and middleware
 * parameters per request, validating them with attributes-php/strictify
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\DI;

use Attributes\Strictify\Exceptions\ValidationException;
use Attributes\Wp\FastEndpoints\Options\Inject;
use ReflectionFunction;
use ReflectionParameter;
use RuntimeException;

use function Attributes\Strictify\call;

/**
 * Dependency injection invoker.
 *
 * Delegates the invocation to strictify's call(), resolving every parameter
 * lazily from the request through a LazyLoadParameters container: From option
 * attributes, statically typed resources, #[Inject] injectables, built-in
 * coercion, and BaseModel hydration from the raw payload. Parameter
 * constraint attributes (e.g. #[Positive]) and missing-parameter errors are
 * enforced by call() itself.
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
        $reflection = new ReflectionFunction(\Closure::fromCallable($handler));
        $parameters = new LazyLoadParameters($providedParameters, $reflection, $this);

        if ($parameters->hasScalarModelUnion()) {
            // strictify's call() cannot deliver a model instance to a
            // scalar|BaseModel union parameter, so invoke directly
            return $parameters->invoke();
        }

        return call($handler, [], $parameters);
    }

    /**
     * @throws ValidationException - If any of the provided parameters are invalid
     * @throws RuntimeException - If the injectable cannot be resolved
     */
    public function resolveInjectable(Inject $inject, ReflectionParameter $parameter, array $providedParameters): mixed
    {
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
}
