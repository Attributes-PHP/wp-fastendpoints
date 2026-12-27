<?php

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Options;

use Attributes\Strictify\Exceptions\NotFoundException;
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
     *
     * @throws NotFoundException - If the source holds no value for the field name
     */
    abstract public function resolve(WP_REST_Request $request): mixed;

    /**
     * Reads the entry named after the field name from $params. Throws
     * NotFoundException when the entry is absent, so strictify falls back
     * to the parameter's default or its own required-field error. An entry
     * holding null is a valid value and is returned as it is.
     *
     * @throws NotFoundException - If the source holds no value for the field name
     */
    protected function readEntry(array $params): mixed
    {
        if (! array_key_exists($this->fieldName, $params)) {
            throw new NotFoundException(sprintf('No definition for "%s".', $this->fieldName));
        }

        return $params[$this->fieldName];
    }
}
