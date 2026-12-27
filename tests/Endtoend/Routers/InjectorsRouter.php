<?php

/**
 * Holds an example of FastEndpoints router with dependencies
 *
 * @since 1.0.0
 *
 * @license MIT
 */

declare(strict_types=1);

use Attributes\Strictify\CallConfigs;
use Attributes\Strictify\Depends;
use Attributes\Wp\FastEndpoints\Router;
use Attributes\Wp\FastEndpoints\Tests\Models\Post;

use function Attributes\Strictify\validate;

$router = new Router('injectors', 'v1');

$router->inject('post', function (WP_REST_Request $request) {
    $postId = $request->get_param('post');
    if ($postId !== null) {
        return validate(get_post((int) $postId, 'ARRAY_A'), new Post);
    }

    return validate(
        $request->is_json_content_type() ? $request->get_json_params() : $request->get_body_params(),
        new Post,
    );
});

$router->endpoint('GET,POST', 'retrieve', function (#[Depends] Post $post) {
    return $post;
})->returns(Post::class);

if (! defined('INJECTORS')) {
    define('INJECTORS', true);

    function hello_world(): string
    {
        return 'Hello World!';
    }
}

$router->inject('hello_world', 'hello_world');

$router->get('hello-world', #[CallConfigs(aliasGenerator: 'snake')] function (
    #[Depends]
    string $helloWorld,
    #[Depends]
    string $hello_world,
) {
    return $helloWorld.$hello_world;
});

return $router;
