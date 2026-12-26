<?php

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Options;

use Attribute;
use Attributes\Strictify\Fields\Dependency;
use WP_REST_Request;

#[Attribute(Attribute::TARGET_PARAMETER)]
class Json implements Dependency
{
    /**
     * The field name strictify resolved for the parameter, alias included
     */
    private string $fieldName = '';

    public function setFieldName(string $fieldName): void
    {
        $this->fieldName = $fieldName;
    }

    /**
     * The value of the parameter, read from the source this option stands for
     */
    public function resolve(WP_REST_Request $request): mixed
    {
        $params = $request->get_json_params() ?: [];

        return $params[$this->fieldName] ?? null;
    }
}
