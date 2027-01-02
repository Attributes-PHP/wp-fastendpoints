<?php

/**
 * Holds tests for registering a single FastEndpoints router
 *
 * @since 1.0.0
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Tests\Integration;

use Attributes\Wp\FastEndpoints\Testing\TestCase;
use Attributes\Wp\FastEndpoints\Tests\Helpers\Helpers;

use function Attributes\Wp\FastEndpoints\Testing\factory;
use function Attributes\Wp\FastEndpoints\Testing\rest;

uses(TestCase::class);

beforeEach(function () {
    rest()->register(Helpers::getRouter('PostsRouter.php'));
});

test('REST API endpoints registered', function () {
    $routes = rest()->routes();

    expect($routes)
        ->toBeArray()
        ->toHaveKeys([
            '/my-posts/v1',
            '/my-posts/v1/(?P<ID>[\\d]+)',
        ])
        ->and($routes['/my-posts/v1/(?P<ID>[\\d]+)'])
        ->toBeArray()
        ->toHaveCount(3);
})->group('single');

test('Retrieving a post by id', function () {
    $userId = factory()->user->create();
    $postId = factory()->post->create(['post_author' => $userId, 'post_title' => 'My title']);

    rest()
        ->actingAs($userId)
        ->get("/my-posts/v1/{$postId}")
        ->assertOk()
        ->assertExactJson([
            'post_author' => $userId,
            'post_title' => 'My title',
            'post_status' => 'publish',
        ]);
})->group('single');

test('Trying to retrieve a post without permissions', function () {
    $postId = factory()->post->create();

    rest()
        ->get("/my-posts/v1/{$postId}")
        ->assertForbidden()
        ->assertExactJson([
            'code' => 403,
            'message' => 'Not enough permissions',
            'data' => ['status' => 403],
        ]);
})->group('single');

test('Updating a post', function () {
    $userId = factory()->user->create();
    $user = get_user_by('id', $userId);
    $user->add_cap('edit_published_posts');
    $postId = factory()->post->create(['post_author' => $userId]);

    rest()
        ->actingAs($userId)
        ->putJson("/my-posts/v1/{$postId}", [
            'post_author' => $userId,
            'post_title' => 'My title',
            'post_status' => 'publish',
        ])
        ->assertStatus(204);
})->group('single');

test('Trying to update a post without permissions', function () {
    $allUserIds = factory()->user->create_many(2);
    $firstUser = get_user_by('id', $allUserIds[0]);
    $firstUser->add_cap('edit_published_posts');
    $postId = factory()->post->create(['post_author' => $allUserIds[1]]);

    rest()
        ->actingAs($allUserIds[1])
        ->put("/my-posts/v1/{$postId}")
        ->assertForbidden()
        ->assertExactJson([
            'code' => 403,
            'message' => 'Not enough permissions',
            'data' => ['status' => 403],
        ]);
})->group('single');

test('Deleting a post', function () {
    $userId = factory()->user->create();
    $user = get_user_by('id', $userId);
    $user->add_cap('delete_published_posts');
    $postId = factory()->post->create(['post_author' => $userId]);

    $response = rest()->actingAs($userId)->delete("/my-posts/v1/{$postId}");
    $response->assertOk();
    expect($response->json())->toBe('Post deleted with success');
})->group('single');

test('Trying to delete a post without permissions', function () {
    $allUserIds = factory()->user->create_many(2);
    $user = get_user_by('id', $allUserIds[0]);
    $user->add_cap('delete_published_posts');
    $postId = factory()->post->create(['post_author' => $allUserIds[1]]);

    rest()
        ->actingAs($allUserIds[0])
        ->delete("/my-posts/v1/{$postId}")
        ->assertForbidden()
        ->assertExactJson([
            'code' => 403,
            'message' => 'Not enough permissions',
            'data' => ['status' => 403],
        ]);
})->group('single');
