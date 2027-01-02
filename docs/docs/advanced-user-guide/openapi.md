---
title: "OpenAPI"
---

Serve an [OpenAPI](https://www.openapis.org/) specification of your endpoints without maintaining it by hand.
WP-FastEndpoints derives the specification from the same declarations that drive validation, so the documentation
cannot drift from the behavior.

## Serve the specification

Call `openapi()` on the router that holds your endpoints:

```php title="Api/Routers/Posts.php"
<?php
$router = new Router('posts', 'v1');

$router->get('/(?P<ID>[\d]+)', function (int $ID) {
    return get_post($ID);
})->returns(Post::class);

$router->openapi();
```

This registers `GET /posts/v1/openapi.json`, serving the OpenAPI 3.1 specification of the router and its
sub-routers. The endpoint serving the specification is left out of the specification itself and hidden from the
REST API index.

The route defaults to `openapi.json`, the title to the site name, and the version to `1.0.0`. Pass your own when
they differ:

```php
<?php
$router->openapi(
    route: 'spec.json',
    title: 'My Plugin API',
    version: '2.0.0',
);
```

## How the specification is derived

Every declaration you already write for validation feeds the specification:

- **Handler signatures describe the input.** Option attributes map to their OpenAPI locations: `#[Url]` to the
  path, `#[Query]` to the query, `#[Header]` to headers, `#[Cookie]` to cookies, `#[Json]` and `#[Body]` to the
  request body, and `#[File]` to a multipart body. A model type-hint without an option attribute reads the request
  payload, and any other scalar reads the path when its name matches a route group, otherwise the query.
- **Route regexes become path templates.** `(?P<ID>[\d]+)` becomes `{ID}`, keeping the regex as the parameter's
  `pattern`. Groups declared on a parent router's base apply to sub-router endpoints too.
- **`returns()` describes the response.** The model given to [`returns()`](/advanced-user-guide/responses)
  becomes the `200` response schema, the same model that filters the response.
- **Dependencies are followed.** A `#[Depends]` parameter documents the request inputs of the factory registered
  with `Router::inject()`, and an option attribute documents the inputs of its `resolve()` signature, nested
  markers included.
- **Models become reusable schemas.** Type-hints, aliases, enums, constraints and defaults are converted into
  `components.schemas`. `#[NoSerialize]` and `#[Sensitive]` properties stay in the schema marked `writeOnly`:
  requests hydrate them, responses never serialize them.
- **`hasCap()` secures the operation.** Endpoints declaring capabilities require an authenticated user. Each
  operation allows either WordPress cookie authentication (`cookieAuth` together with the `X-WP-Nonce` header in
  `nonceAuth`) or Application Passwords (`basicAuth`, HTTP Basic). The schemes are declared in
  `components.securitySchemes`, and the operation lists capability names in `x-capabilities`.

## Document what the code cannot say

Summary, description, tags and deprecation cannot be derived from signatures. Declare them with the `#[OpenApi]`
attribute on the handler, together with anything else the operation needs:

```php
<?php
use Attributes\Wp\FastEndpoints\OpenApi\OpenApi;

$router->get('/(?P<ID>[\d]+)', #[OpenApi(
    summary: 'Fetch a post',
    description: 'Returns a single post by ID.',
    tags: ['posts'],
    operationId: 'getPost',
    responses: [422 => ['description' => 'Validation failed']],
    servers: [['url' => 'https://example.com/wp-json']],
    externalDocs: ['url' => 'https://example.com/docs/posts'],
)]
function (int $ID) {
    return get_post($ID);
})->returns(Post::class);
```

- `operationId` names the operation for client generators.
- `responses` merges per status code over the derived responses: declaring a `422` keeps the derived `200`, and
  re-declaring a status replaces it.
- `servers`, `security` and `externalDocs` apply to the operation; a declared `security` replaces the one derived
  from `hasCap()`.
- `extra` merges last into the operation, winning over derived keys such as `parameters` or `requestBody`.

Attribute arguments must be constant expressions, so dynamic values like translations belong in the
[`fastendpoints_openapi_spec` filter](#customize-the-specification) instead.

## Customize the specification

Two mechanisms complement or override what the generator derives: static declarations next to the code, and the
`fastendpoints_openapi_spec` filter for dynamic changes.

### Document-level fields

Pass an `OpenApi` instance to `openapi(docs:)` to declare the fields of the whole document. Declared fields win
over the derived ones: `info` merges over the derived title and version, and every other field replaces its
top-level key.

```php
<?php
use Attributes\Wp\FastEndpoints\OpenApi\OpenApi;

$router->openapi(
    title: 'My Plugin API',
    version: '2.0.0',
    docs: new OpenApi(
        info: ['contact' => ['name' => 'Support'], 'license' => ['name' => 'MIT']],
        servers: [['url' => 'https://example.com/wp-json']],
        tags: [['name' => 'posts', 'description' => 'Post operations']],
        externalDocs: ['url' => 'https://example.com/docs'],
        security: [['basicAuth' => []]],
        jsonSchemaDialect: 'https://spec.openapis.org/oas/3.1/dialect/base',
        webhooks: ['newPost' => ['post' => ['responses' => ['200' => ['description' => 'OK']]]]],
    ),
);
```

`servers`, `security` and `externalDocs` also work on handler attributes, where they apply to the single operation
(see [Document what the code cannot say](#document-what-the-code-cannot-say)).

### The filter

The served specification passes through the `fastendpoints_openapi_spec` filter, which receives the generated array
and the router, after the `openapi(docs:)` fields were applied. Return the array you want to serve to complement
the generated spec or override parts of it:

```php title="includes/openapi.php"
<?php
use Attributes\Wp\FastEndpoints\Router;

add_filter('fastendpoints_openapi_spec', function (array $spec, Router $router): array {
    // Complement what the generator cannot derive
    $spec['components']['schemas']['Error'] = [
        'type' => 'object',
        'properties' => ['message' => ['type' => 'string']],
    ];

    // Override what the generator derived
    $spec['paths']['/posts/v1/{ID}']['get']['summary'] = 'Fetch a post by ID';

    return $spec;
}, 10, 2);
```

Pass `2` as the accepted arguments so the callback receives the router too, and use it to target a specific router
when several serve specifications.

Every field of the OpenAPI 3.1 specification is reachable: document-level fields through `openapi(docs:)` or the
filter, operation-level fields through the [`#[OpenApi]` attribute](#document-what-the-code-cannot-say) or the
filter, and everything else — path-item fields and the `components` sections beyond `schemas` and
`securitySchemes` (`responses`, `parameters`, `examples`, `requestBodies`, `headers`, `links`, `callbacks`,
`pathItems`) — through the filter, which receives the whole document.

## Limitations

- Only the routes of the router you call `openapi()` on, and its sub-routers, are described. Discovering every
  route registered in WordPress is not covered.
- The specification is generated on each request; no caching is applied.
- `#[Any]` is documented as a query parameter, since OpenAPI has no "any" location.
- Permission callbacks registered through `permission()` cannot be derived and are left out of the specification.
- Only OpenAPI 3.1 output is generated; schemas use 3.1 keywords, such as type arrays, that 3.0 does not understand.
