<?php

/**
 * Holds the base class of the options that read a parameter from the request
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Options;

use Attributes\Strictify\Fields\Dependency;
use WP_REST_Request;

/**
 * Base class of the options that tell strictify where a parameter reads its value from.
 *
 * strictify hands the resolved field name over through setFieldName() and then calls
 * resolve() like a factory, with the current request resolved from the dependencies of
 * the run. The option answers with the entry of its own source, so a parameter declares
 * where it reads from instead of relying on the default lookup.
 *
 * @author André Gil <andre_gil22@hotmail.com>
 */
abstract class Option implements Dependency
{
    /**
     * The field name strictify resolved for the parameter, alias included
     */
    protected string $fieldName = '';

    /**
     * @param  string|null  $name  The entry to read, when it differs from the parameter name
     */
    public function __construct(
        protected ?string $name = null,
    ) {}

    public function setFieldName(string $fieldName): void
    {
        $this->fieldName = $fieldName;
    }

    /**
     * The value of the parameter, read from the source this option stands for
     */
    public function resolve(WP_REST_Request $request): mixed
    {
        $params = $this->params($request);
        $key = $this->name ?? $this->fieldName;

        return $params[$key] ?? null;
    }

    /**
     * The entries of the request this option reads from, indexed by field name
     *
     * @return array<string, mixed>
     */
    abstract protected function params(WP_REST_Request $request): array;
}
