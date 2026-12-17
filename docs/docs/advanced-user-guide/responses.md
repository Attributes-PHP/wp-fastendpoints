---
title: "Responses"
---

When building an API sometimes we might want to return a response directly to the client. For example:

```php
<?php
use Attributes\Strictify\CallConfigs;
$router->get('/posts/(?P<ID>[\d]+)', #[CallConfigs(strict: false)] function (int $ID) {
    return get_post($ID);
})
->returns(Post::class); /* (1) */
```

1. A 500 HTTP error will be raised if unable to find a post because the data structure retrieved by the `*get_post*`
   function will not match the expected response structure e.g. *Post::class*.

The schema is a model extending `Attributes\Strictify\BaseModel`. WP-FastEndpoints validates the response against it and
then serializes it back with `$post->toDict(useAlias: true)`, so the response only holds the model's fields, under the
names the request payload uses, and a field the handler left unset is sent as `null`. Anything the handler returns that
isn't a model is sent as it is.

## Early return

To avoid those scenarios we can either return a WP_Error or a WP_REST_Response.


=== "WP_REST_Response"

    ```php
    <?php
    use Attributes\Strictify\CallConfigs;
    $router->get('/posts/(?P<ID>[\d]+)', #[CallConfigs(strict: false)] function (int $ID) {
        $post = get_post($ID);
        return $post ?: new WP_REST_Response('No posts found', 404);
    })
    ->returns(Post::class);  // This will not be triggered if no posts are found
    ```


=== "WP_Error"

    ```php
    <?php
    use Attributes\Strictify\CallConfigs;
    $router->get('/posts/(?P<ID>[\d]+)', #[CallConfigs(strict: false)] function (int $ID) {
        $post = get_post($ID);
        return $post ?: new WpError(404, 'No posts found');
    })
    ->returns(Post::class);  // This will not be triggered if no posts are found
    ```



### Difference between returning WP_REST_Response or WP_Error

The main difference between returning a WP_Error or a WP_REST_Response
is regarding the JSON returned in the body.


=== "WP_REST_Response"

    ```json
    "No posts found"
    ```


=== "WP_Error"

    ```json
    {
        "error": 404,
        "message": "No posts found",
        "data": {
            "status": 404
        }
    }
    ```


