---
title: "Request life cycle"
---

An endpoint can have multiple optional handlers attached:

1. Permission handlers via `hasCap(...)` or `permission(...)` — check user permissions
2. Middlewares via `middleware(...)`
   1. Run before the handler is called, and/or
   2. Run after the handler is called

## Permission handlers

When a request is received, permission handlers run first. WordPress calls them via
[*`permission_callback`*](https://developer.wordpress.org/rest-api/extending-the-rest-api/routes-and-endpoints/#callbacks).

Unlike WordPress, you can attach one or multiple permission handlers to the same endpoint.

???+ note "Note"
    All permission handlers are wrapped into one callable which is used as the
    `permission_callback` by the endpoint.

Handlers are called in the order they were attached:

```php
<?php
$router->get('/test', function () { return true; })
    ->hasCap('read')              // Called first
    ->hasCap('edit_posts')        // Called second if the first succeeded
    ->permission('__return_true') // Called last if both succeeded
```

Permissions can also be attached to a router. Router permission handlers run before endpoint permission handlers
and are inherited by sub-routers.

```php
<?php
$router->permission('__return_true'); // Called before endpoint permissions

$router->get('/test', function () { return true; })
    ->hasCap('read');
```

## Middlewares

If all permission handlers succeed, middlewares implementing `onRequest` run next.

A middleware can implement `onRequest` and/or `onResponse`. The former runs before
the main endpoint handler, the latter runs after.

!!! warning
    If the main endpoint handler returns a [WP_Error](https://developer.wordpress.org/reference/classes/wp_error/)
    or a [WP_REST_Response](https://developer.wordpress.org/reference/classes/wp_rest_response/),
    subsequent middlewares will not run. See [Responses](/advanced-user-guide/responses).

### onRequest

Middlewares are called in the order they were attached.

```php
<?php
use Attributes\Wp\FastEndpoints\Contracts\Middlewares\Middleware;

class OnRequestMiddleware extends Middleware
{
    public function onRequest(): void
    {
        // Type what you need
    }
}

$router->post('/test', function () { return true; })
    ->middleware(new OnRequestMiddleware())    // Called first
    ->middleware(new DoSomethingMiddleware()); // Called second
```

### onResponse

Middlewares implementing `onResponse` are triggered in the order they were attached.

```php
<?php
use Attributes\Wp\FastEndpoints\Contracts\Middlewares\Middleware;

class OnResponseMiddleware extends Middleware
{
    public function onResponse(): void
    {
        // Type what you need
    }
}

$router->post('/test', function (Post $post) { return $post; })
    ->returns(Post::class)                     // Called first
    ->middleware(new OnResponseMiddleware());  // Called second
```
