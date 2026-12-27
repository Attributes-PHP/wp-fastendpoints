<?php

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Options;

use Attribute;
use WP_REST_Request;

#[Attribute(Attribute::TARGET_PARAMETER)]
class Body extends BaseOption
{
    /**
     * The value of the parameter, read from the source this option stands for
     */
    public function resolve(WP_REST_Request $request): mixed
    {
        return $request->get_body_params()[$this->fieldName] ?? null;
    }
}
