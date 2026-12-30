<?php

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Options;

use Attribute;
use Attributes\Strictify\Exceptions\NotFoundException;
use WP_REST_Request;

#[Attribute(Attribute::TARGET_PARAMETER)]
class Header extends BaseOption
{
    /**
     * @param  string|null  $name  The header to read, when it differs from the parameter name
     */
    public function __construct(
        private ?string $name = null,
    ) {}

    /**
     * The value of the header the parameter reads, resolved by name so that the
     * canonical form WordPress stores (lowercase, dashes) matches either spelling
     */
    public function resolve(WP_REST_Request $request): mixed
    {
        $key = $this->name ?? $this->fieldName;
        $value = $request->get_header($key);

        if ($value === '') {
            throw new NotFoundException(sprintf('No definition for "%s".', $key));
        }

        return $value;
    }
}
