<?php

/**
 * Holds the attribute that documents an endpoint handler for the OpenAPI specification
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\OpenApi;

use Attribute;

/**
 * Documents the operation an endpoint handler implements. Everything else of
 * the operation (parameters, request body, responses) is derived from the
 * handler signature and the endpoint declaration itself, and can be complemented
 * or overridden through this attribute.
 */
#[Attribute(Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD)]
final class OpenApi
{
    /**
     * @param  string|null  $summary  Short summary of the operation.
     * @param  string|null  $description  Longer description of the operation.
     * @param  array<string>  $tags  Tags the operation is grouped by.
     * @param  bool  $deprecated  Whether the operation is deprecated.
     * @param  string|null  $operationId  Unique name of the operation, used by client generators.
     * @param  array<array-key, array>  $responses  Responses per status code, merged over the derived ones.
     * @param  array<string, mixed>  $extra  Extra operation keys, merged last and winning over derived keys.
     */
    public function __construct(
        public ?string $summary = null,
        public ?string $description = null,
        public array $tags = [],
        public bool $deprecated = false,
        public ?string $operationId = null,
        public array $responses = [],
        public array $extra = [],
    ) {}
}
