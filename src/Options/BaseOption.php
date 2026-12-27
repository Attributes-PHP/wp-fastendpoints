<?php

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Options;

use Attributes\Strictify\Fields\Dependency;
use WP_REST_Request;

/**
 * Base class for the request option attributes. Holds the field name
 * strictify resolved for the parameter, alias included, which the concrete
 * options read their value by.
 */
abstract class BaseOption implements Dependency
{
    /**
     * The field name strictify resolved for the parameter, alias included
     */
    protected string $fieldName = '';

    public function setFieldName(string $fieldName): void
    {
        $this->fieldName = $fieldName;
    }

    /**
     * The value of the parameter, read from the source this option stands for
     */
    abstract public function resolve(WP_REST_Request $request): mixed;
}
