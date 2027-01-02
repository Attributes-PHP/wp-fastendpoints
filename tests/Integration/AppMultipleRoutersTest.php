<?php

/**
 * Holds tests for registering multiple FastEndpoints router's
 *
 * @since 1.0.0
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Tests\Integration;

use Attributes\Wp\FastEndpoints\Router;
use Attributes\Wp\FastEndpoints\Testing\TestCase;
use Attributes\Wp\FastEndpoints\Tests\Helpers\Helpers;

use function Attributes\Wp\FastEndpoints\Testing\factory;
use function Attributes\Wp\FastEndpoints\Testing\rest;

uses(TestCase::class);

beforeEach(function () {
    $postsRouter = Helpers::getRouter('PostsRouter.php');
    $actionsRouter = Helpers::getRouter('ActionsRouter.php');
    $router = new Router('my-api', 'v1');
    $router->includeRouter($postsRouter);
    $router->includeRouter($actionsRouter);

    rest()->register($router);
});

test('REST API endpoints registered', function () {
    $routes = rest()->routes();

    expect($routes)
        ->toBeArray()
        ->toHaveKeys([
            '/my-api/v1',
            '/my-api/v1/my-posts/v1/(?P<ID>[\\d]+)',
            '/my-api/v1/my-actions/v2/middleware/on-request/(?P<action>\w+)',
            '/my-api/v1/my-actions/v2/middleware/on-response/(?P<action>\w+)',
            '/my-api/v1/my-actions/v2/permission/(?P<action>\w+)',
            '/my-api/v1/my-actions/v2/bool/permission/(?P<action>\w+)',
        ])
        ->and($routes['/my-api/v1/my-posts/v1/(?P<ID>[\\d]+)'])
        ->toBeArray()
        ->toHaveCount(3)
        ->and($routes['/my-api/v1/my-actions/v2/middleware/on-request/(?P<action>\w+)'])
        ->toBeArray()
        ->toHaveCount(1)
        ->and($routes['/my-api/v1/my-actions/v2/middleware/on-response/(?P<action>\w+)'])
        ->toBeArray()
        ->toHaveCount(1)
        ->and($routes['/my-api/v1/my-actions/v2/permission/(?P<action>\w+)'])
        ->toBeArray()
        ->toHaveCount(1)
        ->and($routes['/my-api/v1/my-actions/v2/bool/permission/(?P<action>\w+)'])
        ->toBeArray()
        ->toHaveCount(1);
})->group('multiple');

test('Retrieving a post by id', function () {
    $userId = factory()->user->create();
    $postId = factory()->post->create(['post_author' => $userId]);

    rest()
        ->actingAs($userId)
        ->get("/my-api/v1/my-posts/v1/{$postId}")
        ->assertOk();
})->group('multiple');

test('Updating a post', function () {
    $userId = factory()->user->create();
    $user = get_user_by('id', $userId);
    $user->add_cap('edit_published_posts');
    $postId = factory()->post->create(['post_author' => $userId]);

    rest()
        ->actingAs($userId)
        ->putJson("/my-api/v1/my-posts/v1/{$postId}", [
            'post_author' => $userId,
            'post_title' => 'My title',
            'post_status' => 'publish',
        ])
        ->assertStatus(204);
})->group('multiple');

test('Deleting a post', function () {
    $userId = factory()->user->create();
    $user = get_user_by('id', $userId);
    $user->add_cap('delete_published_posts');
    $postId = factory()->post->create(['post_author' => $userId]);

    rest()
        ->actingAs($userId)
        ->delete("/my-api/v1/my-posts/v1/{$postId}")
        ->assertOk();
})->group('multiple');

test('Trigger error in a middleware', function (string $middlewareType, string $errorMessage) {
    rest()
        ->get("/my-api/v1/my-actions/v2/middleware/{$middlewareType}/error")
        ->assertStatus(469)
        ->assertExactJson([
            'code' => 469,
            'message' => $errorMessage,
            'data' => ['status' => 469],
        ]);
})->with([
    ['on-request',  'Triggered error action before handling request'],
    ['on-response', 'Triggered error action before sending response'],
])->group('multiple');

test('Trigger success in a middleware', function (string $middlewareType) {
    rest()->get("/my-api/v1/my-actions/v2/middleware/{$middlewareType}/success")
        ->assertOk();
})->with(['on-request', 'on-response'])->group('multiple');

test('Trigger no permissions in permission callback - WP Error', function () {
    rest()
        ->get('/my-api/v1/my-actions/v2/permission/notAllowed')
        ->assertForbidden()
        ->assertExactJson([
            'code' => 403,
            'message' => 'Failed permission callback check',
            'data' => ['status' => 403],
        ]);
})->group('multiple');

test('Trigger no permissions in permission callback - boolean', function () {
    rest()
        ->get('/my-api/v1/my-actions/v2/bool/permission/notAllowed')
        ->assertUnauthorized()
        ->assertExactJson([
            'code' => 'rest_forbidden',
            'message' => 'Sorry, you are not allowed to do that.',
            'data' => ['status' => 401],
        ]);
})->group('multiple');

test('Trigger has permissions in permission callback', function (string $endpoint) {
    rest()->get($endpoint)
        ->assertOk();
})
    ->with(['/my-api/v1/my-actions/v2/permission/allowed', '/my-api/v1/my-actions/v2/bool/permission/allowed'])
    ->group('multiple');
