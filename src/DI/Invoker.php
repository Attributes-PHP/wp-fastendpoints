<?php

/**
 * Holds a dependency injection invoker that resolves the dependencies of each
 * endpoint and middleware
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\DI;

use Attributes\Strictify\Exceptions\ValidationException;
use Attributes\Wp\FastEndpoints\Options\Inject;
use ReflectionParameter;
use RuntimeException;

use function Attributes\Strictify\call;

/**
 * Dependency injection invoker.
 *
 * Delegates the invocation to attributes-php/strictify's call(), which asks
 * LazyLoadParameters for the dependency of every parameter it resolves.
 *
 * @author André Gil <andre_gil22@hotmail.com>
 */
class Invoker
{
    /**
     * Injectables indexed by name
     *
     * @var array<string, mixed>
     */
    protected array $injectables = [];

    /**
     * Injectables already resolved, indexed by name
     *
     * @var array<string, mixed>
     */
    protected array $resolvedInjectables = [];

    /**
     * Injectables being resolved, used to detect infinite loops
     *
     * @var array<string, true>
     */
    protected array $callStack = [];

    /**
     * @param  array<string, mixed>  $injectables  Injectables indexed by name.
     */
    public function setInjectables(array $injectables): void
    {
        $this->injectables = array_merge($this->injectables, $injectables);
    }

    /**
     * Calls a handler, injecting and validating its parameters.
     *
     * @param  callable  $handler  The handler to be called.
     * @param  array  $providedParameters  Arguments to be passed in handlers.
     * @return mixed The handler result.
     *
     * @throws ValidationException - If any of the handler parameters are invalid
     * @throws RuntimeException - If an injectable cannot be resolved
     */
    public function call(callable $handler, array $providedParameters): mixed
    {
        return call(
            $handler,
            [],
            new LazyLoadParameters(
                providedParameters: $providedParameters,
                invoker: $this,
            ),
        );
    }

    /**
     * Resolves an #[Inject] injectable, instantiating it once.
     *
     * @param  Inject  $inject  The inject attribute of the parameter.
     * @param  ReflectionParameter  $parameter  The parameter to be injected.
     * @param  array  $providedParameters  Arguments to be passed in the injectable.
     * @return mixed The injectable value.
     *
     * @throws ValidationException - If the injectable parameters are invalid
     * @throws RuntimeException - If the injectable cannot be found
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
