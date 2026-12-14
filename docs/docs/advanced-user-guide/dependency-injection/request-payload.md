---
title: "Request payload"
---

As you might be already familiar WP-FastEndpoints allows you to fetch request data via function arguments, and optionally
you can validate that data via type-hinting.

### Built-in type-hints

By default, when you rely on built-in PHP types or when no type-hint is used, WP-FastEndpoints will look for the
data in the url or in the query parameters, in this order. However, if desired this behaviour can be changed via
*#[Attributes]*.

### Strict by default

Handlers are strict, like models: the value has to match the type-hint. WordPress hands over url, query, header,
cookie and form values as strings, so a route such as `(?P<ID>[\d]+)` filled into `int $ID` reports
`Must be integer` for the string `'10'` instead of coercing it.

Declare `#[CallConfigs(strict: false)]` on the handler to let strictify coerce the request values to the
type-hints it declares:

```php
<?php
use Attributes\Strictify\CallConfigs;

$router->get('/posts/(?P<ID>[\d]+)', #[CallConfigs(strict: false)] function (int $ID) {
    // Your logic
});
```

JSON payloads are typed by the client, so the same handler stays strict there: an `int` property fed by a JSON
string is a client error, not something to coerce.


=== "Looks-up for URL or query parameter"

    ```php
    <?php
    use Attributes\Strictify\CallConfigs;

    $router->get('/posts', #[CallConfigs(strict: false)] function (int $ID) {
        // Your logic
    });
    ```




=== "Looks-up for a header"

    ```php
    <?php
    use Attributes\Strictify\Fields\Alias;
    use Attributes\Wp\FastEndpoints\Options\Header;

    $router->get('/user', function (#[Header, Alias('authorization')] string $token) {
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

A parameter reads the payload entry named exactly after it, so `int $post_id` picks up `post_id` and
`int $postId` picks up `postId`. Two attributes bend that rule, and they're not only for built-in type-hints: a
class type-hint honours them as well.

For a single parameter, `#[Alias]` names the entry to read:

```php
<?php
use Attributes\Strictify\CallConfigs;
use Attributes\Strictify\Fields\Alias;

$router->get('(?P<post_id>[\d]+)', #[CallConfigs(strict: false)] function (#[Alias('post_id')] int $postId) {
    // Your logic
});
```

To do it for every parameter of a handler, put `#[CallConfigs]` above the function:

```php
<?php
use Attributes\Strictify\CallConfigs;

$router->get('(?P<post_id>[\d]+)', #[CallConfigs(aliasGenerator: 'snake', strict: false)] function (int $postId) {
    // $postId reads post_id
});
```

`aliasGenerator` accepts `snake`, `camel`, `kebab` or `pascal`. The same attribute also turns on the
`strToLower`, `strToUpper` and `stripWhitespace` normalizations strictify applies before validating a value, and
carries `strict`, described above. See
[strictify's call reference](https://strictify.attributes-php.com/reference/functions/) for the full list.

### Custom classes

For more complex types of data structures we can rely on custom classes. If you know how to write a class you know how
to validate a request in WP-FastEndpoints.

By default, when you rely on type-hints from custom classes WP-FastEndpoints will look for the data either in the
JSON or body of the current request. However, as with built-in type-hints, this behaviour can be changed via *#[Attributes]*.

```php
<?php
use Attributes\Strictify\BaseModel;

class HelloWorld extends BaseModel {
    public string $name;
}
```

!!! tip
    Custom classes must extend `Attributes\Strictify\BaseModel`: those are the ones that WP-FastEndpoints hydrates and
    validates. Built-in type-hints and the special classes below don't need it.


=== "Looks-up for JSON or body parameters"

    ```php
    <?php
    $router->post('/hello', function (HelloWorld $hello) {
        // Your logic
    });
    ```




=== "Looks-up for URL or query parameters"

    ```php
    <?php
    use Attributes\Wp\FastEndpoints\Options\Url;    
    use Attributes\Wp\FastEndpoints\Options\Query;

    $router->post('/hello', function (#[Url, Query] HelloWorld $hello) {
        // Your logic
    });
    ```



#### How to type-hint arrays?

PHP doesn't provide a way to properly type-hint an array's elements. Model the array as a property of a model and let
[strictify's array shapes](https://strictify.attributes-php.com/reference/fields/) do the rest:

```php
<?php
use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Fields\{Dict, Sequence};
use const Attributes\Strictify\{T_INT, T_STRING};

class SayHello extends BaseModel {
    #[Sequence(of: T_STRING)]           // ['Andre', 'Gil']
    public array $names;

    #[Sequence(of: HelloWorld::class)]  // [['name' => 'Andre']]
    public array $hellos;

    #[Dict(key: T_INT, of: T_STRING)]   // [1 => 'Andre', 2 => 'Gil']
    public array $namesById;
}

$router->get('/say-hello', function (SayHello $payload) {
    foreach ($payload->hellos as $hello) {
        echo "Hello $hello->name!";
    }
});
```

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
    use Attributes\Strictify\CallConfigs;

    $router->get('/required', #[CallConfigs(strict: false)] function (int $id) {
        return $id;
    });
    ```




=== "Optional property"

    ```php
    <?php
    use Attributes\Strictify\CallConfigs;

    $router->get('/optional', #[CallConfigs(strict: false)] function (int $id = 0) {
        return $id;
    });
    ```




=== "Optional payload"

    ```php
    <?php
    $router->get('/payload/optional', function (?HelloWorld $hello = null) {
        return $hello ? $hello->name : "No payload";
    });
    ```


