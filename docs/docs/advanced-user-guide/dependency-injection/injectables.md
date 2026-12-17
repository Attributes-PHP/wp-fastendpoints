---
title: "Dependencies"
---

A common scenario while creating API's is the need to share resources or logic across multiple endpoints or handlers.
This is where *dependencies* can be useful.

Register the dependency on the router with `inject()`, then consume it with a `#[Depends]` parameter. The registered
value is a factory: [strictify](https://strictify.attributes-php.com/guides/dependencies/) calls it and injects the
result.

```php
<?php
use Attributes\Strictify\Depends;

$router->inject('user', function (): WP_User {
    if (! is_user_logged_in()) {
        return new WpError(401, "Ups! You need to login first");
    }
    return wp_get_current_user();
});

$router->get('/posts', function (#[Depends] WP_User $user) {
    // Your logic
}));

$router->get('/user', function (#[Depends] WP_User $user) {
    // Your logic
});
```

#### Naming a dependency

A `#[Depends]` parameter reads the dependency named after it. Use strictify's `#[Alias]` when the name you want is not
a valid parameter name, or when the parameter is called something else:

```php
<?php
use Attributes\Strictify\Depends;
use Attributes\Strictify\Fields\Alias;

function hello_world() { return "Hello world!"; }

$router->inject('hello_world', 'hello_world');

$router->get('/hello', function (#[Depends, Alias('hello_world')] string $hello) {
    return $hello;
}));
```

#### Building a dependency once

By default every point that consumes a dependency builds its own. Add `cache: true` to file the value for the rest of
the handler, so a factory and the handler share one instance:

```php
<?php
use Attributes\Strictify\Depends;
use Attributes\Strictify\Fields\Alias;

$router->inject('db', fn (): PDO => new PDO('sqlite::memory:'));
$router->inject('users', fn (#[Depends(cache: true), Alias('db')] PDO $db) => new UsersRepository($db));

$router->get('/users', function (
    #[Depends(cache: true), Alias('db')]
    PDO $db,
    #[Depends]
    UsersRepository $users,
) {
    // $db === $users->db: the connection was built once
});
```

Each WordPress callback is its own run, so a dependency the permission handler and the endpoint handler both consume is
built once for the permission check and once for the request.

#### How it resolves dependencies?

A factory declares the dependencies it builds from as its parameters, and each parameter name is the name of another
dependency. Anything else it needs it can take from the request, since the handler and the factory share the same
dependencies:

```php
<?php
$router->inject('post', function (WP_REST_Request $request) {
    return validate(get_post((int) $request->get_param('post'), 'ARRAY_A'), new Post);
});

$router->get('/posts', function (#[Depends] Post $post) {
    return $post;
});
```

Middleware, permission handlers and the endpoint handler itself can all consume dependencies.
