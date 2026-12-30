<?php

/**
 * Holds tests for the SpecGenerator class and the Router::openapi() endpoint.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Tests\Unit\OpenApi;

use Attributes\Strictify\Depends;
use Attributes\Wp\FastEndpoints\OpenApi\OpenApi;
use Attributes\Wp\FastEndpoints\OpenApi\SpecGenerator;
use Attributes\Wp\FastEndpoints\Options\Cookie;
use Attributes\Wp\FastEndpoints\Options\File;
use Attributes\Wp\FastEndpoints\Options\Header;
use Attributes\Wp\FastEndpoints\Options\Json;
use Attributes\Wp\FastEndpoints\Options\Query;
use Attributes\Wp\FastEndpoints\Options\Url;
use Attributes\Wp\FastEndpoints\Router;
use Attributes\Wp\FastEndpoints\Tests\Helpers\FakeRestServer;
use Attributes\Wp\FastEndpoints\Tests\Helpers\Helpers;
use Attributes\Wp\FastEndpoints\Tests\Models\Post;
use Brain\Monkey;
use Brain\Monkey\Functions;
use WP_REST_Request;

beforeEach(function () {
    Depends::cacheScope(per: 'run');
    Depends::cacheClear();
    Monkey\setUp();
    Functions\when('register_rest_route')->justReturn(true);
    FakeRestServer::$routes = [];
    Functions\when('rest_get_server')->alias(static fn (): FakeRestServer => new FakeRestServer);
});

afterEach(function () {
    Monkey\tearDown();
});

mutates(SpecGenerator::class);

test('Operation derives path, parameters, docs and responses from the endpoint', function () {
    $router = new Router('my-posts', 'v1');
    $router
        ->get('(?P<ID>[\d]+)', #[OpenApi(summary: 'Fetch a post', tags: ['posts'])]
        function (#[Url] int $ID, #[Query] string $search = ''): array {
            return [];
        })
        ->returns(Post::class);
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);

    expect($spec['openapi'])
        ->toBe('3.0.3')
        ->and($spec['info'])
        ->toBe(['title' => 'Test API', 'version' => '1.0.0'])
        ->and($spec['paths']['/my-posts/v1/{ID}']['get'])
        ->toBe([
            'responses' => [
                '200' => [
                    'description' => 'Successful response',
                    'content' => [
                        'application/json' => ['schema' => ['$ref' => '#/components/schemas/Post']],
                    ],
                ],
            ],
            'summary' => 'Fetch a post',
            'tags' => ['posts'],
            'parameters' => [
                ['name' => 'ID', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string']],
            ],
        ])
        ->and($spec['components']['schemas'])
        ->toHaveKey('Post');
})->group('openapi', 'spec');

test('Model type-hints become the request body', function () {
    $router = new Router('my-api', 'v1');
    $router->post('posts', function (Post $post): array {
        return [];
    });
    $router->post('multi', function (Post $post, #[Json('meta')] array $meta): array {
        return [];
    });
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);

    expect($spec['paths']['/my-api/v1/posts']['post']['requestBody'])
        ->toBe([
            'content' => [
                'application/json' => ['schema' => ['$ref' => '#/components/schemas/Post']],
            ],
            'required' => true,
        ])
        ->and($spec['paths']['/my-api/v1/multi']['post']['requestBody'])
        ->toBe([
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'post' => ['$ref' => '#/components/schemas/Post'],
                            'meta' => ['type' => 'array'],
                        ],
                        'required' => ['post', 'meta'],
                    ],
                ],
            ],
            'required' => true,
        ]);
})->group('openapi', 'spec');

test('Option attributes map to their OpenAPI locations and DI parameters are skipped', function () {
    $router = new Router('my-api', 'v1');
    $router->get('options', function (
        WP_REST_Request $request,
        #[Header('x-token')]
        string $token,
        #[Cookie]
        string $session,
        #[Query('page')]
        int $page = 1,
    ): array {
        return [];
    });
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);

    expect($spec['paths']['/my-api/v1/options']['get']['parameters'])
        ->toBe([
            ['name' => 'x-token', 'in' => 'header', 'required' => true, 'schema' => ['type' => 'string']],
            ['name' => 'session', 'in' => 'cookie', 'required' => true, 'schema' => ['type' => 'string']],
            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']],
        ]);
})->group('openapi', 'spec');

test('File options become a multipart request body', function () {
    $router = new Router('my-api', 'v1');
    $router->post('upload', function (#[File] array $my_file): array {
        return [];
    });
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);

    expect($spec['paths']['/my-api/v1/upload']['post']['requestBody'])
        ->toBe([
            'content' => [
                'multipart/form-data' => [
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'my_file' => ['type' => 'string', 'format' => 'binary'],
                        ],
                        'required' => ['my_file'],
                    ],
                ],
            ],
            'required' => true,
        ]);
})->group('openapi', 'spec');

test('Unattributed scalar type-hints read the url parameters first, then the query', function () {
    $router = new Router('my-api', 'v1');
    $router->get('posts/(?P<ID>[\d]+)', function (int $ID, string $search = ''): array {
        return [];
    });
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);

    expect($spec['paths']['/my-api/v1/posts/{ID}']['get']['parameters'])
        ->toBe([
            ['name' => 'ID', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
            ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string']],
        ]);
})->group('openapi', 'spec');

test('Specifications include sub-routers and exclude the endpoint serving them', function () {
    $router = new Router('my-api', 'v1');
    $router->get('ping', fn (): array => ['pong' => true]);

    $subRouter = new Router('posts');
    $subRouter->get('(?P<ID>[\d]+)', fn (int $ID): array => []);
    $router->includeRouter($subRouter);

    $specEndpoint = $router->openapi('openapi.json', title: 'Test API', version: '2.0.0');
    $router->registerEndpoints();
    $subRouter->registerEndpoints();

    $spec = Helpers::getNonPublicClassProperty($specEndpoint, 'handler')();

    expect($spec['info'])
        ->toBe(['title' => 'Test API', 'version' => '2.0.0'])
        ->and($spec['paths'])
        ->toHaveKeys(['/my-api/v1/ping', '/my-api/v1/posts/{ID}'])
        ->and($spec['paths'])
        ->not->toHaveKey('/my-api/v1/openapi.json');
})->group('openapi', 'spec');

test('Complete specifications discover every route and enrich FastEndpoints endpoints', function () {
    FakeRestServer::$routes = [
        '/wp/v2/posts' => [
            [
                'methods' => ['GET' => true],
                'callback' => '__return_true',
                'args' => ['per_page' => ['type' => 'integer', 'default' => 10]],
            ],
        ],
        '/my-api/v1/ping' => [
            ['methods' => ['GET' => true], 'callback' => '__return_true', 'args' => []],
        ],
        '/my-api/v1/openapi.json' => [
            ['methods' => ['GET' => true], 'callback' => '__return_true', 'args' => []],
        ],
    ];

    $router = new Router('my-api', 'v1');
    $router->get('ping', #[OpenApi(summary: 'Ping')]
    function (): array {
        return ['pong' => true];
    });
    $specEndpoint = $router->openapi('openapi.json', title: 'Test API', version: '2.0.0');
    $router->registerEndpoints();

    $spec = Helpers::getNonPublicClassProperty($specEndpoint, 'handler')();

    expect($spec['paths'])
        ->toHaveKeys(['/wp/v2/posts', '/my-api/v1/ping'])
        ->and($spec['paths'])
        ->not
        ->toHaveKey('/my-api/v1/openapi.json')
        ->and($spec['paths']['/wp/v2/posts']['get']['parameters'])
        ->toBe([
            ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 10]],
        ])
        ->and($spec['paths']['/my-api/v1/ping']['get']['summary'])
        ->toBe('Ping');
})->group('openapi', 'spec');
