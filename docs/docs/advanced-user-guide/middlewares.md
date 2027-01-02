---
title: "Middlewares"
---

Middlewares run code before and/or after a request is handled.

You are likely already familiar with `returns(...)`, which is a middleware.
You can also create your own.

```php
<?php
use Attributes\Wp\FastEndpoints\Contracts\Middlewares\Middleware;

class MyCustomMiddleware extends Middleware
{
    /**
     * Triggered before the main handler runs,
     * after checking user permissions.
     */
    public function onRequest(): void /* (1) */
    {
        // Early return is supported. See the Responses page.
    }

    /**
     * Triggered after the main handler,
     * before sending a response to the client.
     */
    public function onResponse(): void /* (2) */
    {
        // Early return is supported. See the Responses page.
    }
}

$router->get('/test', function () {
    return true;
})
->middleware(new MyCustomMiddleware());
```

1. Supports all features that a regular endpoint supports,
   e.g. [dependencies](/advanced-user-guide/dependency-injection/injectables) and
   [typed request data](/advanced-user-guide/dependency-injection/request-payload).
   Return a `WP_Error` or `WP_REST_Response` to short-circuit. See [Responses](/advanced-user-guide/responses).
2. Same as `onRequest`.

???+ note "Tip"
    You can implement both `onRequest` and `onResponse`, but only create the one you need
    to avoid unnecessary overhead.
