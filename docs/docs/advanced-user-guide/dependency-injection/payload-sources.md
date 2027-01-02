---
title: "Payload sources"
---

WP-FastEndpoints resolves handler arguments from the current request. The source is selected by an option attribute when
one is present, or by the parameter's type-hint otherwise. This page lists every source and shows the request shape each
one expects.

## Common rules

- Option attributes are imported from `Attributes\Wp\FastEndpoints\Options`.
- A constructor name such as `#[Query('post_id')]` overrides the entry name. Without one, the option uses the
  parameter's resolved field name.
- `#[Alias]` and `#[CallConfigs(aliasGenerator: ...)]` change that field name before the source is read.
- A missing named entry throws `NotFoundException`, allowing strictify to apply the parameter's default or report a
  required-field error.
- Values are returned to strictify without source-specific casting. Handlers coerce in loose mode by default;
  `#[CallConfigs(strict: true)]` disables coercion.

Option attributes are intended for built-in and array type-hints. Putting one on a class type-hint is rejected; leave
model parameters without an option so strictify can hydrate them. Strictify currently uses an option provider's raw
result as the argument instead of hydrating that result into a model.

## Option attributes

### `#[Query]` — query string

Reads one entry from `$request->get_query_params()`.

```php
<?php
use Attributes\Wp\FastEndpoints\Options\Query;

$router->get('/posts', function (#[Query('post_id')] int $id) {
    return get_post($id);
});
```

Expected request:

```text
GET /posts?post_id=10
```

`#[Query] int $post_id` reads the `post_id` entry without an explicit constructor name. Route parameters are not read.

### `#[Url]` — route parameters

Reads one entry from `$request->get_url_params()`, meaning named captures in the route regex.

```php
<?php
use Attributes\Wp\FastEndpoints\Options\Url;

$router->get('/posts/(?P<post_id>[\d]+)', function (#[Url] int $post_id) {
    return get_post($post_id);
});
```

Expected request:

```text
GET /posts/10
```

The route captures `post_id=10`. Query parameters are not read.

### `#[Body]` — form and body parameters

Reads from `$request->get_body_params()`, typically form-encoded or multipart data rather than decoded JSON.

```php
<?php
use Attributes\Wp\FastEndpoints\Options\Body;

$router->post('/posts', function (#[Body('post_id')] int $id) {
    return get_post($id);
});
```

Expected form body:

```text
post_id=10&post_title=Hello
```

With a name, only that entry is returned. Without a name, the **whole body-parameter array** is returned:

```php
<?php
$router->post('/posts', function (#[Body] array $payload) {
    return $payload;
});
```

### `#[Json]` — decoded JSON body

Reads from `$request->get_json_params() ?: []`.

```php
<?php
use Attributes\Wp\FastEndpoints\Options\Json;

$router->post('/posts', function (#[Json('post_id')] int $id) {
    return get_post($id);
});
```

Expected request body:

```json
{
    "post_id": 10,
    "post_title": "Hello"
}
```

With a name, only that entry is returned. Without a name, the **whole decoded JSON array** is returned:

```php
<?php
$router->post('/posts', function (#[Json] array $payload) {
    return $payload;
});
```

An empty or absent JSON payload becomes `[]` for the whole-payload form.

### `#[Header]` — HTTP headers

Reads `$request->get_header($name)`.

```php
<?php
use Attributes\Wp\FastEndpoints\Options\Header;

$router->get('/posts', function (#[Header('Authorization')] string $token) {
    return $token;
});
```

Expected HTTP header:

```text
Authorization: Bearer secret-token
```

WordPress canonicalizes header names, so case and dash spellings resolve consistently. An empty header value is treated
as missing.

### `#[Cookie]` — HTTP cookies

Reads directly from `$_COOKIE[$name]`.

```php
<?php
use Attributes\Wp\FastEndpoints\Options\Cookie;

$router->get('/posts', function (#[Cookie('session_id')] string $sessionId) {
    return $sessionId;
});
```

Expected HTTP header:

```text
Cookie: session_id=abc123
```

Without a constructor name, `#[Cookie] string $session_id` reads `$_COOKIE['session_id']`.

### `#[File]` — uploaded files

Reads one entry from `$request->get_file_params()`. The value is the uploaded-file metadata array, not the file contents.

```php
<?php
use Attributes\Wp\FastEndpoints\Options\File;

$router->post('/avatar', function (#[File('avatar')] array $upload) {
    return $upload;
});
```

Expected request: a multipart form containing a file field named `avatar`. Without a constructor name,
`#[File] array $avatar` reads that same field.

### `#[Any]` — merged WordPress parameters

Reads one entry from `$request->get_params()` instead of a single dedicated source.

```php
<?php
use Attributes\Wp\FastEndpoints\Options\Any;

$router->post('/posts/(?P<post_id>[\d]+)', function (#[Any] int $post_id) {
    return get_post($post_id);
});
```

WordPress merges these sources by default:

```text
URL → QUERY → BODY → JSON → FILE → DEFAULT
```

Later sources override earlier ones with the same key. The order can be changed with WordPress's
`rest_request_parameter_order` filter. Thus `#[Any]` is merged-source lookup with precedence, not a random source choice.

## Parameters without an option

These rules apply when the parameter has no option attribute and no `#[Depends]` marker.

### Special classes

These parameters receive current objects rather than payload data:

```php
<?php
$router->get('/posts', function (
    WP_REST_Request $request,
    WP_REST_Response $response,
    Endpoint $endpoint,
) {
    // Injected by WP-FastEndpoints.
});
```

`WP_REST_Response` and `Endpoint` are resolved when the current execution context provides them.

### Built-in type-hints and untyped parameters

Built-in types and parameters without a type-hint read one entry from:

```php
<?php
$request->get_url_params() + $request->get_query_params()
```

URL parameters win when both sources contain the same key.

```php
<?php
$router->get('/posts/(?P<id>[\d]+)', function (
    int $id,
    string $search,
    array $filters,
    $untyped,
) {
    // $id      → route entry "id"
    // $search  → query entry "search"
    // $filters → query entry "filters"
    // $untyped → URL/query entry "untyped"
});
```

Expected request:

```text
GET /posts/10?search=php&filters[status]=publish&untyped=value
```

### Models and body embedding

`BaseModel` parameters read from `$request->get_json_params()` for JSON requests and
`$request->get_body_params()` otherwise.

A single model receives the whole payload:

```php
<?php
use Attributes\Strictify\BaseModel;

class Post extends BaseModel
{
    public string $post_title;
}

class Category extends BaseModel
{
    public string $name;
}

$router->post('/posts', function (Post $post) {
    return $post->toDict();
});
```

```json
{
    "post_title": "Hello"
}
```

Multiple body parameters are embedded under their resolved field names:

```php
<?php
$router->post('/posts', function (Post $post, Category $category) {
    return [$post->toDict(), $category->toDict()];
});
```

```json
{
    "post": { "post_title": "Hello" },
    "category": { "name": "News" }
}
```

The body-parameter count includes implicit class type-hints and named `#[Body('...')]` or `#[Json('...')]` options.
It excludes query/url scalars, special classes, `#[Depends]` injections, variadics, and whole-payload options without a
name. Other option attributes do not make a parameter an implicit body parameter.

### Arrays, sequences, and dictionaries

A direct `array $filters` parameter without an option reads its entry from URL/query parameters, like other built-in
types. For validated array shapes, declare `#[Sequence]` or `#[Dict]` on a **model property**:

```php
<?php
use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Fields\{Dict, Sequence};
use const Attributes\Strictify\{T_INT, T_STRING};

class BulkPublish extends BaseModel
{
    #[Sequence(of: T_INT)]
    public array $postIds;

    #[Dict(key: T_STRING, of: T_STRING)]
    public array $statusByPostId;
}

$router->post('/posts/bulk-publish', function (BulkPublish $bulk) {
    return $bulk->toDict();
});
```

```json
{
    "postIds": [10, 11],
    "statusByPostId": {
        "10": "publish",
        "11": "draft"
    }
}
```

Strictify's `call()` does not apply property array-shape specifications to direct handler array parameters. Model the
shape as a model property when element validation is required.

### Enums

Enums are supported as model properties. Strictify coerces backed enums from their backing value and pure enums from
the case name:

```php
<?php
enum Status: string
{
    case Publish = 'publish';
}

class PostFilter extends BaseModel
{
    public Status $status;
}

$router->post('/posts/filter', function (PostFilter $filter) {
    return $filter->status;
});
```

```json
{
    "status": "publish"
}
```

!!! warning "Direct enum parameters"
    Standalone enum parameters are not resolved from request scalars by default. Enum arms in handler unions are coerced
    by strictify when a built-in arm supplies the scalar value, as in `int|Status`.

### Unions

Union resolution follows this order:

1. If any arm is built-in, try the URL/query entry first. An existing entry wins even if later validation fails.
2. If that entry is absent and class arms exist, try the JSON/body payload.
3. Try each direct `BaseModel` arm until one hydrates successfully. Native declaration order applies by default, and
   `#[Union]` arm order takes precedence.

```php
<?php
$router->post('/posts', function (int|Post $post) {
    // ?post=15       → integer 15 through the built-in arm
    // JSON post data → Post through the model arm
});

$router->get('/status', function (int|Status $status) {
    // ?status=publish → Status::PUBLISH through the enum arm
});
```

With multiple body parameters, the model arm reads its embedded entry. A built-in-only union such as `int|string` never
falls back to the body.

A union with multiple direct model arms uses the first arm that accepts the payload:

```php
<?php
$router->post('/posts', function (Post|Category $payload) {
    // JSON {"name": "News"} → Category, after Post rejects the payload
});
```

If no model arm accepts the payload, strictify reports the last validation error. Type-hints with no direct model arm
are still rejected when a payload value is required. Nullable models such as `?Post` still work.

`#[Union]` arm order belongs to strictify's validation, coercion, and model hydration, not to WP-FastEndpoints' source
selection. Exact scalar matches and scalar coercions keep strictify's priority over enum coercion.

### Intersections

The default resolver does not hydrate an intersection member-by-member from an array. A required pure intersection is
therefore rejected:

```php
<?php
$router->post('/posts', function (Countable&Iterator $payload) {
    // 422: JSON/body arrays cannot hydrate this intersection.
});
```

This also applies when one member extends `BaseModel`. A DNF union can still hydrate a direct model arm:

```php
<?php
$router->post('/posts', function (Post|(Countable&Iterator)|int $post) {
    // ?post=15       → integer 15
    // JSON post data → Post through the direct model arm
});
```

An intersection can be supplied as an already-constructed object through `#[Depends]`; the default payload resolver does
not construct it.

## Missing values and strictness

For every source, an absent named entry follows strictify's normal fallback:

```php
<?php
$router->get('/posts', function (int $id = 0) {
    // Missing "id" → 0
});

$router->get('/posts', function (int $id) {
    // Missing "id" → required-field validation error
});
```

Handlers coerce scalar values in loose mode by default. Declare `#[CallConfigs(strict: true)]` on the handler when the
value must already match the declared type. Models follow the run unless they declare their own
`#[ModelConfigs(strict: ...)]`.
