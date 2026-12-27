<?php

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Options;

use Attribute;
use Attributes\Strictify\Exceptions\NotFoundException;
use WP_REST_Request;

#[Attribute(Attribute::TARGET_PARAMETER)]
class Cookie extends BaseOption
{
    /**
     * The value of the parameter, read from the source this option stands for
     */
    public function resolve(WP_REST_Request $request): mixed
    {
        if (! array_key_exists($this->fieldName, $_COOKIE)) {
            throw new NotFoundException(sprintf('No definition for "%s".', $this->fieldName));
        }

        return $_COOKIE[$this->fieldName];
    }
}
