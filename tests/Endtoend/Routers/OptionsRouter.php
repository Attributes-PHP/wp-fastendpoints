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
use Attributes\Strictify\Fields\Alias;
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

$router->endpoint('GET,POST', 'default/(?P<urlParam>[\d]+)', #[CallConfigs(strict: false)]
function (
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

$router->get('query', #[CallConfigs(strict: false)]
function (
    #[Query, Alias('post_id')]
    int $postId,
    #[Query, Alias('all_posts')]
    string $allPosts = '',
): array {
    return [
        'post_id' => $postId,
        'all_posts' => $allPosts,
    ];
});

$router->get('url/(?P<post_id>[\d]+)', #[CallConfigs(strict: false)]
function (#[Url] int $post_id): int {
    return $post_id;
});

$router->get('json', function (#[Json, Alias('post_id')] int $id): int {
    return $id;
});

$router->endpoint('GET,POST', 'body', #[CallConfigs(strict: false)]
function (
    #[Body, Alias('post_id')]
    int $postId,
): int {
    return $postId;
});

$router->get('header', #[CallConfigs(strict: false)]
function (
    #[Header, Alias('post_id')]
    int $postId,
    #[Header, Alias('all_posts')]
    string $allPosts = '',
): array {
    return [
        'post_id' => $postId,
        'all_posts' => $allPosts,
    ];
});

$router->get('header-name', #[CallConfigs(strict: false)]
function (#[Header('post-id')] int $postId): int {
    return $postId;
});

$router->get('cookie', #[CallConfigs(strict: false)]
function (
    #[Cookie, Alias('post_id')]
    int $postId,
    #[Cookie, Alias('all_posts')]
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

$router->post('any', #[CallConfigs(strict: false)]
function (#[Any, Alias('post_id')] int $postId): int {
    return $postId;
});

$router->post('any/(?P<post_id>[\d]+)', #[CallConfigs(strict: false)]
function (#[Any, Alias('post_id')] int $postId): int {
    return $postId;
});

return $router;
