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
sub-routers. The endpoint serving the specification is left out of the specification itself.

The title defaults to the site name and the version to `1.0.0`. Pass your own when they differ:

```php
$router->openapi(title: 'My Plugin API', version: '2.0.0');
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
- **`hasCap()` secures the operation.** Endpoints declaring capabilities require an authenticated user: the
  operation carries a `security` requirement over `basicAuth` (HTTP Basic, meaning WordPress application
  passwords), declared in `components.securitySchemes`, and lists the capability names in `x-capabilities`.

## Document what the code cannot say

Summary, description, tags and deprecation cannot be derived from signatures. Declare them with the `#[OpenApi]`
attribute on the handler:

```php
<?php
use Attributes\Wp\FastEndpoints\OpenApi\OpenApi;

$router->get('/(?P<ID>[\d]+)', #[OpenApi(
    summary: 'Fetch a post',
    description: 'Returns a single post by ID.',
    tags: ['posts'],
)]
function (int $ID) {
    return get_post($ID);
})->returns(Post::class);
```

## Limitations

- Only the routes of the router you call `openapi()` on, and its sub-routers, are described. Discovering every
  route registered in WordPress is not covered.
- The specification is generated on each request; no caching is applied.
- `#[Any]` is documented as a query parameter, since OpenAPI has no "any" location.
- Authentication is documented as HTTP Basic (application passwords). Browser cookie + nonce authentication
  satisfies the same `hasCap()` checks at runtime but is not declared.
- Permission callbacks registered through `permission()` cannot be derived and are left out of the specification.
