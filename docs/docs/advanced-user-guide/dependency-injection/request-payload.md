---
title: "Request payload"
---

As you might be already familiar WP-FastEndpoints allows you to fetch request data via function arguments, and optionally
you can validate that data via type-hinting.

For every option and type-hint with its expected request shape, see the complete
[Payload sources reference](payload-sources.md).

### Built-in type-hints

By default, when you rely on built-in PHP types or when no type-hint is used, WP-FastEndpoints will look for the
data in the url or in the query parameters, in this order. However, if desired this behaviour can be changed via
*#[Attributes]*.

### Loose by default

Handlers coerce values to their type-hints: WordPress hands url, query, header, cookie and form values over as
strings, so a route such as `(?P<ID>[\d]+)` filled into `int $ID` receives the integer `10` for the string `'10'`.

When a value must match the type-hint exactly, declare `#[CallConfigs(strict: true)]` on the handler. JSON
payloads are typed by the client, so a string sent where an integer is declared reports `Must be integer`
instead of being coerced:

```php
<?php
use Attributes\Strictify\CallConfigs;
use Attributes\Wp\FastEndpoints\Options\Json;

$router->post('/posts', #[CallConfigs(strict: true)] function (#[Json('id')] int $id) {
    return get_post($id);
});
```

The attribute is per handler. Models follow the run too, unless the model itself declares
`#[ModelConfigs(strict: true)]`.


=== "Looks-up for URL or query parameter"

    ```php
    <?php
    $router->get('/posts', function (int $ID) {
        // Your logic
    });
    ```




=== "Looks-up for a header"

    ```php
    <?php
    use Attributes\Wp\FastEndpoints\Options\Header;

    $router->get('/user', function (#[Header('Authorization')] string $token) {
        // Your logic
    });
    ```



The following is a list of all those type-hints:

- bool
- int
- float
- string
- callable
- array
- object

#### Matching the field name

A parameter reads the payload entry named exactly after it, so `$post_id` picks up `post_id` and `$postId` picks up
`postId`. Two attributes bend that rule, and they're not only for built-in type-hints: a class type-hint honours them
as well.

For a single parameter, `#[Alias]` names the entry to read:

```php
<?php
use Attributes\Strictify\Fields\Alias;

$router->get('(?P<post_id>[\d]+)', function (#[Alias('post_id')] int $postId) {
    return get_post($postId);
});
```

`#[Header]` also takes the entry name as its own argument, so a header parameter needs no separate `#[Alias]`:
`#[Header('Authorization')] string $token` reads the `Authorization` header — WordPress canonicalizes header
names, so any case resolves. The other single-entry options read the entry named after the parameter, or the one
`#[Alias]` declares. `#[Body]` and `#[Json]` are the exception: without a name, they return the whole payload.

To do it for every parameter of a handler, put `#[CallConfigs]` above the function:

```php
<?php
use Attributes\Strictify\CallConfigs;

$router->get('(?P<post_id>[\d]+)', #[CallConfigs(aliasGenerator: 'snake')] function (int $postId) {
    // $postId reads post_id
});
```

`aliasGenerator` accepts `snake`, `camel`, `kebab` or `pascal`. The same attribute also turns on the
`strToLower`, `strToUpper` and `stripWhitespace` normalizations strictify applies before validating a value, and
carries `strict`, described above. See
[strictify's call reference](https://strictify.attributes-php.com/call/) for the full list.

### Custom classes

For more complex types of data structures we can rely on custom classes. If you know how to write a class you know how
to validate a request in WP-FastEndpoints.

By default, when you rely on type-hints from custom classes WP-FastEndpoints looks for the data in the JSON or body
of the current request and hydrates the model from it. Option attributes are intended for built-in and array type-hints;
class type-hints use the default payload resolver because strictify does not hydrate option-provider results.

```php
<?php
use Attributes\Strictify\BaseModel;

class Post extends BaseModel {
    public string $post_title;
    public string $post_content;
    public string $post_status;
}
```

!!! tip
    Custom classes must extend `Attributes\Strictify\BaseModel`: those are the ones that WP-FastEndpoints hydrates and
    validates. Built-in type-hints and the special classes below don't need it.


```php
<?php
$router->post('/posts', function (Post $post) {
    return wp_insert_post($post->toDict(), true);
});
```

A single model parameter receives the whole payload. When a handler declares multiple body parameters, each model
reads the entry named after it instead:

```php
<?php
class Category extends BaseModel {
    public string $name;
}

$router->post('/posts', function (Post $post, Category $category) {
    return [$post->toDict(), $category->toDict()];
});
```

```json
{
    "post": {
        "post_title": "My title",
        "post_content": "My content",
        "post_status": "publish"
    },
    "category": { "name": "News" }
}
```

Parameters with a named `#[Body('...')]` or `#[Json('...')]` option also count as body parameters. Query and url
scalars, the special classes below, and `#[Depends]` injections don't. Union type-hints try each direct `BaseModel` arm
until one hydrates; pure intersections and type-hints without a direct model arm are rejected.


#### How to type-hint arrays?

PHP doesn't provide a way to properly type-hint an array's elements. Model the array as a property of a model and let
[strictify's array shapes](https://strictify.attributes-php.com/guides/nested-models/) do the rest:

```php
<?php
use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Fields\{Dict, Sequence};
use const Attributes\Strictify\{T_INT, T_STRING};

class BulkPublish extends BaseModel {
    #[Sequence(of: T_INT)]             // [10, 11, 12]
    public array $postIds;

    #[Sequence(of: T_STRING)]          // ['news', 'php']
    public array $tags;

    #[Dict(key: T_INT, of: T_STRING)]  // [10 => 'publish', 11 => 'draft']
    public array $statusByPostId;
}

$router->post('/posts/bulk-publish', function (BulkPublish $bulk) {
    foreach ($bulk->postIds as $postId) {
        wp_update_post([
            'ID' => $postId,
            'post_status' => $bulk->statusByPostId[$postId] ?? 'publish',
        ]);
        wp_set_post_tags($postId, $bulk->tags);
    }
});
```

`#[Sequence(of: ...)]` takes a type constant, such as `T_INT`, or a model class, e.g.
`#[Sequence(of: Post::class)]` for a list of the `Post` models above. `#[Dict(of: ...)]` describes its values and
`key:` its keys.

### Special classes

When an argument has a type-hint it usually means that the request payload should follow that class structure. However,
there are three special classes which don't follow this pattern:

- [*WP_REST_Request*](https://developer.wordpress.org/reference/classes/wp_rest_request/) - Can be used to retrieve the
  current request
- [*WP_REST_Response*](https://developer.wordpress.org/reference/classes/wp_rest_response/) - Can be used to retrieve
  the response to be sent to the client, in case of a success. You could change the response HTTP status code or the data 
  which is sent to the client (wouldn't recommend the last one though).
- [*Endpoint*](https://github.com/Attributes-PHP/wp-fastendpoints/blob/main/src/Endpoint.php#L44) - The current endpoint
  instance. You shouldn't ever need this one.


=== "Get current request"

    ```php
    <?php
    $router->get('/request', function (WP_REST_Request $request) {
        return $request->get_params();
    });
    ```




=== "Change HTTP status code of a response"

    ```php
    <?php
    $router->get('/response/204', function (WP_REST_Response $response) {
        $response->set_status(204);
    });
    ```



### Required vs optional properties

Until now, we have seen most how to specify required properties from a request payload. In case your property is optional
you can rely on default values for that, like the following.


=== "Required property"

    ```php
    <?php
    $router->get('/posts', function (int $id) {
        return get_post($id);
    });
    ```




=== "Optional property"

    ```php
    <?php
    $router->get('/posts', function (int $id = 0) {
        return get_post($id);
    });
    ```




=== "Optional payload"

    ```php
    <?php
    $router->get('/payload/optional', function (?Post $post = null) {
        return $post ? wp_insert_post($post->toDict(), true) : 'No payload';
    });
    ```


