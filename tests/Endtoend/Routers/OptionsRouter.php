<?php

/**
 * Holds an example of FastEndpoints router with options, used by the end-to-end tests
 *
 * @since 1.0.0
 *
 * @license MIT
 */

declare(strict_types=1);

use Attributes\Strictify\CallConfigs;
use Attributes\Wp\FastEndpoints\Options\Any;
use Attributes\Wp\FastEndpoints\Options\Body;
use Attributes\Wp\FastEndpoints\Options\Cookie;
use Attributes\Wp\FastEndpoints\Options\File;
use Attributes\Wp\FastEndpoints\Options\Header;
use Attributes\Wp\FastEndpoints\Options\Json;
use Attributes\Wp\FastEndpoints\Options\Query;
use Attributes\Wp\FastEndpoints\Options\Url;
use Attributes\Wp\FastEndpoints\Router;
use Attributes\Wp\FastEndpoints\Tests\Models\Post;

$router = new Router('options', 'v1');

$router->endpoint('GET,POST', 'default/(?P<urlParam>[\d]+)', function (
    int $urlParam,
    int $queryParam,
    Post $post,
): array {
    return [
        'urlParam' => $urlParam,
        'queryParam' => $queryParam,
        'post' => $post->toDict(useAlias: true),
    ];
});

$router->get('query', #[CallConfigs(aliasGenerator: 'snake')]
function (
    #[Query]
    int $postId,
    #[Query]
    string $allPosts = '',
): array {
    return [
        'post_id' => $postId,
        'all_posts' => $allPosts,
    ];
});

$router->get('url/(?P<post_id>[\d]+)', function (#[Url] int $post_id): int {
    return $post_id;
});

$router->get('json', function (#[Json('post_id')] int $id): int {
    return $id;
});

$router->endpoint('GET,POST', 'body', #[CallConfigs(aliasGenerator: 'snake')]
function (
    #[Body]
    int $postId,
): int {
    return $postId;
});

$router->get('header', #[CallConfigs(aliasGenerator: 'snake')]
function (
    #[Header]
    int $postId,
    #[Header]
    string $allPosts = '',
): array {
    return [
        'post_id' => $postId,
        'all_posts' => $allPosts,
    ];
});

$router->get('header-name', function (#[Header('post-id')] int $postId): int {
    return $postId;
});

$router->get('cookie', #[CallConfigs(aliasGenerator: 'snake')]
function (
    #[Cookie]
    int $postId,
    #[Cookie]
    string $allPosts = '',
): array {
    return [
        'post_id' => $postId,
        'all_posts' => $allPosts,
    ];
});

$router->post('file', function (#[File] array $my_file) {
    return $my_file;
});

$router->post('any', #[CallConfigs(aliasGenerator: 'snake')]
function (#[Any] int $postId): int {
    return $postId;
});

$router->post('any/(?P<post_id>[\d]+)', #[CallConfigs(aliasGenerator: 'snake')]
function (#[Any] int $postId): int {
    return $postId;
});

return $router;
