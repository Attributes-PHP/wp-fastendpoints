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
 * Documents the OpenAPI specification, at the operation level when declared
 * as an attribute on an endpoint handler, and at the document level when an
 * instance is given to Router::openapi(docs:). Everything not declared here
 * is derived from the handler signatures and the endpoint declarations
 * themselves, and declared fields win over the derived ones.
 *
 * Fields existing at both levels in the OpenAPI specification (servers,
 * security, externalDocs) apply to whichever level reads them; tags are a
 * list of names at the operation level and a list of tag objects at the
 * document level, mirroring the specification.
 */
#[Attribute(Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD)]
final class OpenApi
{
    /**
     * @param  string|null  $summary  Short summary of the operation.
     * @param  string|null  $description  Longer description of the operation.
     * @param  array  $tags  Operation tag names, or tag objects at the document level.
     * @param  bool  $deprecated  Whether the operation is deprecated.
     * @param  string|null  $operationId  Unique name of the operation, used by client generators.
     * @param  array<array-key, array>  $responses  Responses per status code, merged over the derived ones.
     * @param  array<string, mixed>  $extra  Extra operation keys, merged last and winning over derived keys.
     * @param  array  $servers  Server objects, at the operation or document level.
     * @param  array  $security  Security requirement objects, replacing the derived ones.
     * @param  array  $externalDocs  External documentation object, at the operation or document level.
     * @param  array  $info  Info fields (contact, license, summary, description, termsOfService),
     *                       merged over the derived title and version. Document level only.
     * @param  string|null  $jsonSchemaDialect  JSON Schema dialect of the document. Document level only.
     * @param  array  $webhooks  Webhook path items, keyed by name. Document level only.
     */
    public function __construct(
        public ?string $summary = null,
        public ?string $description = null,
        public array $tags = [],
        public bool $deprecated = false,
        public ?string $operationId = null,
        public array $responses = [],
        public array $extra = [],
        public array $servers = [],
        public array $security = [],
        public array $externalDocs = [],
        public array $info = [],
        public ?string $jsonSchemaDialect = null,
        public array $webhooks = [],
    ) {}
}
