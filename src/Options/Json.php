<?php

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Options;

use Attribute;
use Attributes\Strictify\Exceptions\NotFoundException;
use WP_REST_Request;

#[Attribute(Attribute::TARGET_PARAMETER)]
class Json extends BaseOption
{
    /**
     * The value of the parameter, read from the source this option stands for
     */
    public function resolve(WP_REST_Request $request): mixed
    {
        $params = $request->get_json_params() ?: [];

        if (! array_key_exists($this->fieldName, $params)) {
            throw new NotFoundException(sprintf('No definition for "%s".', $this->fieldName));
        }

        return $params[$this->fieldName];
    }
}
