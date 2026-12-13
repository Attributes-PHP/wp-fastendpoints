---
title: "Request payload"
---

As you might be already familiar WP-FastEndpoints allows you to fetch request data via function arguments, and optionally
you can validate that data via type-hinting.

### Built-in type-hints

By default, when you rely on built-in PHP types, DateTime, DateTimeInterface or when no type-hint is used,
WP-FastEndpoints will look for the data in the url or in the query parameters, in this order. However, if desired this
behaviour can be changed via *#[Attributes]*.


=== "Looks-up for URL or query parameter"

    ```php
    <?php
    use Attributes\Strictify\Fields\Constraints\Positive;
    $router->get('/posts', function (#[Positive] int $ID) {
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
- [*DateTime*](https://www.php.net/manual/en/class.datetime.php)
- [*DateTimeInterface*](https://www.php.net/manual/en/class.datetimeinterface.php)

### Parameter aliases

By default, a parameter looks up its value under its own name. Declare `#[CallConfigs(aliasGenerator: 'snake')]` on the
handler to derive every parameter name in snake case instead — handy for WP-style `post_id` params — and use
`Attributes\Strictify\Fields\Alias` on a single parameter for any other custom name:

```php
<?php
use Attributes\Strictify\CallConfigs;

$router->get('/posts', #[CallConfigs(aliasGenerator: 'snake')] function (int $postId) {
    // Looks up the "post_id" url/query parameter
});
```

### Custom classes

For more complex types of data structures we can rely on custom classes. If you know how to write a class you know how
to validate a request in WP-FastEndpoints.

By default, when you rely on type-hints from custom classes WP-FastEndpoints will look for the data either in the
JSON or body of the current request. However, as with built-in type-hints, this behaviour can be changed via *#[Attributes]*.

```php
<?php
class HelloWorld {
    public string $name;
}
```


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

Unfortunately, PHP doesn't provide a way to properly type-hint array's.

To solve this issue, just add `#[Sequence(...)]` attribute to an array property. Each array element
is then validated and hydrated as the given Sequence type or types.

```php
<?php
use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Fields\Sequence;
use const Attributes\Strictify\T_STRING;

$router->get('/say-hello', function (#[Sequence(of: T_STRING)] array $allHellos) {
    foreach ($allHellos as $hello) {
        echo "Hello $hello!";
    }
});
```

!!! tip
    [attributes-php/strictify](https://packagist.org/packages/Attributes-PHP/strictify) provides typed-array attributes,
    like: 1) [*Sequence*](https://github.com/Attributes-PHP/strictify/blob/main/src/Fields/Sequence.php) and
    2) [*Dict*](https://github.com/Attributes-PHP/strictify/blob/main/src/Fields/Dict.php), plus scalar types such as
    `int`, `string`, `bool` or nested models.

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
    use Attributes\Strictify\Fields\Constraints\Positive;
    $router->get('/required', function (#[Positive] int $id) {
        return $id;
    });
    ```




=== "Optional property"

    ```php
    <?php
    use Attributes\Strictify\Fields\Constraints\Positive;
    $router->get('/optional', function (#[Positive] int $id = 0) {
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


