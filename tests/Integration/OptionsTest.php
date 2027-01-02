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

use function Attributes\Wp\FastEndpoints\Testing\rest;

uses(TestCase::class);

beforeEach(function () {
    rest()->register(Helpers::getRouter('OptionsRouter.php'));
});

// Defaults

test('Default option', function (bool $isJson) {
    $post = [
        'ID' => 10,
        'post_author' => 15,
        'post_title' => 'My title',
        'post_status' => 'publish',
        'post_type' => 'post',
    ];

    $args = ['query' => ['queryParam' => '11']];
    if ($isJson) {
        $args['json'] = $post;
    } else {
        $args['body'] = $post;
    }

    rest()
        ->request('GET', '/options/v1/default/10', $args)
        ->assertOk()
        ->assertJson([
            'urlParam' => 10,
            'queryParam' => 11,
            'post' => [
                'post_author' => 15,
                'post_title' => 'My title',
                'post_status' => 'publish',
            ],
        ]);
})
    ->with([true, false])
    ->group('options', 'default');

// Query

test('Query option', function (mixed $value, mixed $expectedValue) {
    rest()
        ->get('/options/v1/query', [
            'query' => [
                'post_id' => $value,
                'all_posts' => "$value,$value,$value",
            ],
        ])
        ->assertOk()
        ->assertJson([
            'post_id' => $expectedValue,
            'all_posts' => "$value,$value,$value",
        ]);
})
    ->with('query')
    ->group('options', 'query');

// Url

test('Url option', function (mixed $value, mixed $expectedValue) {
    $response = rest()->get("/options/v1/url/$value");
    $response->assertOk();
    expect($response->json())->toBeInt()->toBe($expectedValue);
})
    ->with('url')
    ->group('options', 'url');

// Json

test('Json option', function () {
    $response = rest()->request('GET', '/options/v1/json', [
        'json' => ['post_id' => 10],
    ]);
    $response->assertOk();
    expect($response->json())->toBeInt()->toBe(10);
})->group('options', 'json');

// Body

test('Body option', function () {
    $response = rest()->request('GET', '/options/v1/body', [
        'body' => ['post_id' => 10],
    ]);
    $response->assertOk();
    expect($response->json())->toBeInt()->toBe(10);
})->group('options', 'body');

// Header

test('Header option', function (mixed $value, mixed $expectedValue) {
    rest()
        ->get('/options/v1/header', [
            'headers' => [
                'post_id' => $value,
                'all_posts' => "$value,$value,$value",
            ],
        ])
        ->assertOk()
        ->assertJson([
            'post_id' => $expectedValue,
            'all_posts' => "$value,$value,$value",
        ]);
})
    ->with('header')
    ->group('options', 'header');

test('Header option with the name declared on the attribute', function () {
    $response = rest()->get('/options/v1/header-name', [
        'headers' => ['post-id' => '10'],
    ]);
    $response->assertOk();
    expect($response->json())->toBeInt()->toBe(10);
})->group('options', 'header');

// Cookie

test('Cookie option', function (mixed $value, mixed $expectedValue) {
    rest()
        ->get('/options/v1/cookie', [
            'cookies' => [
                'post_id' => $value,
                'all_posts' => "$value,$value,$value",
            ],
        ])
        ->assertOk()
        ->assertJson([
            'post_id' => $expectedValue,
            'all_posts' => "$value,$value,$value",
        ]);
})
    ->with('cookie')
    ->group('options', 'cookie');

// File

test('File option', function () {
    rest()
        ->post('/options/v1/file', [
            'files' => ['my_file' => ['full_path' => 'hello-world.txt']],
        ])
        ->assertOk()
        ->assertJson([
            'full_path' => 'hello-world.txt',
        ]);
})->group('options', 'file');

// Any

test('Any option - query', function () {
    $response = rest()->post('/options/v1/any', [
        'query' => ['post_id' => 10],
    ]);
    $response->assertOk();
    expect($response->json())->toBeInt()->toBe(10);
})->group('options', 'any');

test('Any option - url', function () {
    $response = rest()->post('/options/v1/any/10');
    $response->assertOk();
    expect($response->json())->toBeInt()->toBe(10);
})->group('options', 'any');

test('Any option - json', function () {
    $response = rest()->post('/options/v1/any', [
        'json' => ['post_id' => 10],
    ]);
    $response->assertOk();
    expect($response->json())->toBeInt()->toBe(10);
})->group('options', 'any');

test('Any option - body', function () {
    $response = rest()->post('/options/v1/any', [
        'body' => ['post_id' => 10],
    ]);
    $response->assertOk();
    expect($response->json())->toBeInt()->toBe(10);
})->group('options', 'any');
