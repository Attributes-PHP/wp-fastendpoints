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

The values a factory builds are kept for the whole request, permission handlers included. Add `useCache: true` to the
points that should reuse a value built earlier in the request:

```php
<?php
use Attributes\Strictify\Depends;

$router->inject('currentUser', fn (): WP_User => wp_get_current_user());

$router->get('/posts', function (#[Depends(useCache: true)] WP_User $user) {
    // reuse the user the permission handler already built
}))
->permission(function (#[Depends] WP_User $currentUser) {
    return $currentUser->exists();
});
```

A point without the flag builds its own value, so every consumer that wants the shared instance declares it.

#### How it resolves dependencies?

A factory declares the dependencies it builds from as its parameters. A parameter name is the name of another
dependency, and marking it `#[Depends]` gets it built, so services compose. Anything else it needs it can take from the
request, since the handler and the factory share the same dependencies:

```php
<?php
$router->inject('post', function (WP_REST_Request $request) {
    return validate(get_post((int) $request->get_param('post'), 'ARRAY_A'), new Post);
});

$router->get('/posts', function (#[Depends] Post $post) {
    return $post;
});
```

!!! warning "Union factory parameters"
    Strictify 1.11 hydrates a plain `BaseModel` factory parameter, but not a `BaseModel` arm of a factory union such as
    `int|Post`; the factory receives the raw array instead. Hydrate the request payload explicitly as above until
    [strictify#67](https://github.com/Attributes-PHP/strictify/issues/67) is implemented.

Middleware, permission handlers and the endpoint handler itself can all consume dependencies.
