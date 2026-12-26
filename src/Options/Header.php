<?php

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Options;

use Attribute;
use WP_REST_Request;

#[Attribute(Attribute::TARGET_PARAMETER)]
class Header extends Option
{
    /**
     * The value of the header the parameter reads, resolved by name so that the
     * canonical form WordPress stores (lowercase, dashes) matches either spelling
     */
    public function resolve(WP_REST_Request $request): mixed
    {
        $value = $request->get_header($this->name ?? $this->fieldName);

        return $value === '' ? null : $value;
    }

    protected function params(WP_REST_Request $request): array
    {
        $allHeaders = [];
        foreach ($request->get_headers() as $name => $value) {
            $allHeaders[$name] = $request->get_header($name);
        }

        return $allHeaders;
    }
}
