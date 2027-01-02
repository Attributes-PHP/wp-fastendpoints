<?php

/**
 * Holds tests for testing injecting dependencies in an endpoint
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
    rest()->register(Helpers::getRouter('InjectorsRouter.php'));
});

test('Inject Post via ID', function (?array $jsonBody) {
    $userId = factory()->user->create();
    $postId = factory()->post->create(['post_author' => $userId, 'post_title' => 'My title']);

    $args = ['query' => ['post' => $postId]];
    if ($jsonBody !== null) {
        $args['json'] = $jsonBody;
    }

    rest()
        ->request('GET', '/injectors/v1/retrieve', $args)
        ->assertOk()
        ->assertExactJson([
            'post_author' => $userId,
            'post_title' => 'My title',
            'post_status' => 'publish',
        ]);
})
    ->with([
        null,
        [[
            'ID' => 10,
            'post_author' => 15,
            'post_title' => 'This should be ignored',
            'post_status' => 'ignored',
            'post_type' => 'ignored',
        ]],
    ])
    ->group('injectors');

test('Inject Post via JSON data', function (bool $isJson) {
    $bodyParams = [
        'ID' => 10,
        'post_author' => 15,
        'post_title' => 'My title',
        'post_status' => 'publish',
        'post_type' => 'post',
    ];

    $args = $isJson ? ['json' => $bodyParams] : ['body' => $bodyParams];

    rest()
        ->request('GET', '/injectors/v1/retrieve', $args)
        ->assertOk()
        ->assertExactJson([
            'post_author' => 15,
            'post_title' => 'My title',
            'post_status' => 'publish',
        ]);
})
    ->with([true, false])
    ->group('injectors');

test('Injected function result', function () {
    $response = rest()->get('/injectors/v1/hello-world');
    $response->assertOk();
    expect($response->json())->toBeString()->toBe('Hello World!Hello World!');
})->group('injectors');
