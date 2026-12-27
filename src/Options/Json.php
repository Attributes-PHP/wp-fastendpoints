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
     * @param  string|null  $name  The entry to read, when it differs from the parameter name
     */
    public function __construct(
        private ?string $name = null,
    ) {}

    /**
     * The value of the parameter, read from the source this option stands for
     */
    public function resolve(WP_REST_Request $request): mixed
    {
        $key = $this->name ?? $this->fieldName;
        $params = $request->get_json_params() ?: [];

        if (! array_key_exists($key, $params)) {
            throw new NotFoundException(sprintf('No definition for "%s".', $key));
        }

        return $params[$key];
    }
}
