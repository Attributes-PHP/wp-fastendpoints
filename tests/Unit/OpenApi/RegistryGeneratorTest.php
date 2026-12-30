<?php

/**
 * Holds tests for the RegistryGenerator class.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Tests\Unit\OpenApi;

use Attributes\Wp\FastEndpoints\OpenApi\RegistryGenerator;
use Attributes\Wp\FastEndpoints\Tests\Helpers\FakeRestServer;
use Brain\Monkey;
use Brain\Monkey\Functions;

beforeEach(function () {
    Monkey\setUp();
    FakeRestServer::$routes = [];
    Functions\when('rest_get_server')->alias(static fn (): FakeRestServer => new FakeRestServer);
});

afterEach(function () {
    Monkey\tearDown();
});

mutates(RegistryGenerator::class);

test('Discovers registered routes with their argument schemas', function () {
    FakeRestServer::$routes = [
        '/wp/v2/posts' => [
            [
                'methods' => ['GET' => true, 'POST' => true],
                'callback' => '__return_true',
                'args' => [
                    'per_page' => ['type' => 'integer', 'default' => 10, 'validate_callback' => 'is_numeric'],
                    'search' => ['type' => 'string'],
                ],
            ],
        ],
        '/wp/v2/posts/(?P<id>[\d]+)' => [
            [
                'methods' => 'GET',
                'callback' => '__return_true',
                'args' => [
                    'id' => ['type' => 'integer', 'required' => true],
                    'context' => ['type' => ['string', 'null'], 'enum' => ['view', 'edit']],
                ],
            ],
        ],
    ];

    $spec = (new RegistryGenerator('Test API', '1.0.0'))->generate();

    expect($spec['openapi'])
        ->toBe('3.0.3')
        ->and($spec['info'])
        ->toBe(['title' => 'Test API', 'version' => '1.0.0'])
        ->and($spec['paths']['/wp/v2/posts']['get']['parameters'])
        ->toBe([
            ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 10]],
            ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string']],
        ])
        ->and($spec['paths']['/wp/v2/posts']['post']['requestBody'])
        ->toBe([
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'per_page' => ['type' => 'integer', 'default' => 10],
                            'search' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ])
        ->and($spec['paths']['/wp/v2/posts/{id}']['get']['parameters'])
        ->toBe([
            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
            [
                'name' => 'context',
                'in' => 'query',
                'schema' => ['type' => 'string', 'nullable' => true, 'enum' => ['view', 'edit']],
            ],
        ]);
})->group('openapi', 'registry');

test('Excludes the path serving the specification', function () {
    FakeRestServer::$routes = [
        '/wp/v2/posts' => [['methods' => ['GET' => true], 'args' => []]],
        '/my-api/v1/openapi.json' => [['methods' => ['GET' => true], 'args' => []]],
    ];

    $spec = (new RegistryGenerator('Test API', '1.0.0'))->generate('/my-api/v1/openapi.json');

    expect($spec['paths'])
        ->toHaveKey('/wp/v2/posts')
        ->and($spec['paths'])
        ->not->toHaveKey('/my-api/v1/openapi.json');
})->group('openapi', 'registry');
