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
     * The whole JSON payload when no name is given, so a model or array
     * type-hint hydrates from it. A single entry when a name is passed.
     */
    public function resolve(WP_REST_Request $request): mixed
    {
        $params = $request->get_json_params() ?: [];

        if ($this->name === null) {
            return $params;
        }

        if (! array_key_exists($this->name, $params)) {
            throw new NotFoundException(sprintf('No definition for "%s".', $this->name));
        }

        return $params[$this->name];
    }
}
