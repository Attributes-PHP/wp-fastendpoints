---
title: "Dependency injection"
---

Each REST endpoint has its unique logic and data requirements.

For that reason, WP-FastEndpoints provides dependency injection support for all handlers:
permission handlers, the main endpoint handler, and middlewares.

With dependency injection, endpoints stay clean.

=== "With dependency injection"

    ```php
    <?php
    // We only need the ID, so we type $ID
    $router->get('/posts/(?P<ID>[\\d]+)', function (int $ID) {
        return get_post($ID);
    });

    // We don't need anything, so no arguments are defined
    $router->get('/posts/random', function () {
        $allPosts = get_posts();
        return $allPosts ? $allPosts[array_rand($allPosts)] : new WpError(404, 'No posts found');
    });
    ```

=== "No dependency injection"

    ```php
    <?php
    // Unable to fetch a dynamic parameter, have to work with the $request argument
    $router->get('/posts/(?P<ID>[\\d]+)', function ($request) {
        return get_post($request->get('ID'));
    });

    // Forced to accept $request even if not used
    $router->get('/posts/random', function ($request) {
        $allPosts = get_posts();
        return $allPosts ? $allPosts[array_rand($allPosts)] : new WpError(404, 'No posts found');
    });
    ```
