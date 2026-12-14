<?php

/**
 * Holds tests for the dependency injection layer.
 *
 * @since 1.0.0
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Tests\Unit\Schemas;

use Attributes\Strictify\CallConfigs;
use Attributes\Strictify\Exceptions\NotFoundException;
use Attributes\Strictify\Fields\Alias;
use Attributes\Wp\FastEndpoints\DI\Invoker;
use Attributes\Wp\FastEndpoints\DI\LazyLoadParameters;
use Attributes\Wp\FastEndpoints\Endpoint;
use Attributes\Wp\FastEndpoints\Helpers\WpError;
use Attributes\Wp\FastEndpoints\Options\Header;
use Attributes\Wp\FastEndpoints\Options\Inject;
use Attributes\Wp\FastEndpoints\Options\Json;
use Attributes\Wp\FastEndpoints\Options\Query;
use Attributes\Wp\FastEndpoints\Tests\Helpers\Helpers;
use Attributes\Wp\FastEndpoints\Tests\Models\Post;
use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use ReflectionFunction;
use ReflectionProperty;
use WP_REST_Request;
use WP_REST_Response;

beforeEach(function () {
    Functions\when('__')->returnArg();
    Monkey\setUp();
});

afterEach(function () {
    Monkey\tearDown();
});

mutates(
    Invoker::class,
    LazyLoadParameters::class,
);

// Injectables

test('Inject dependencies', function () {
    $endpoint = new Endpoint('POST', '/inject', function (
        #[Inject]
        string $user,
        #[Inject('getFirstName')]
        string $firstName,
    ) {
        return "$firstName $user";
    });
    $endpoint
        ->getInvoker()
        ->setInjectables([
            'getFirstName' => fn () => 'Andre',
            'getLastName' => fn () => 'Gil',
            'user' => fn (
                #[Inject]
                string $getFirstName,
                #[Inject('getLastName')]
                string $lastName,
            ) => "$getFirstName $lastName",
        ]);
    $req = Mockery::mock(WP_REST_Request::class);
    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', 'Andre Andre Gil')
        ->toHaveProperty('status', 200);
})->group('di', 'inject');

test('Only resolves injected dependencies once', function () {
    $endpoint = new Endpoint('POST', '/inject', function (
        #[Inject]
        string $user,
        #[Inject('getFirstName')]
        string $firstName,
    ) {
        return "$firstName $user";
    });
    $calledTimes = ['firstName' => 0, 'lastName' => 0, 'user' => 0];
    $endpoint
        ->getInvoker()
        ->setInjectables([
            'getFirstName' => function () use (&$calledTimes) {
                $calledTimes['firstName']++;

                return 'Andre';
            },
            'getLastName' => function () use (&$calledTimes) {
                $calledTimes['lastName']++;

                return 'Gil';
            },
            'user' => function (#[Inject] string $getFirstName, #[Inject('getLastName')] string $lastName) use (
                &$calledTimes,
            ) {
                $calledTimes['user']++;

                return "$getFirstName $lastName";
            },
        ]);

    $req = Mockery::mock(WP_REST_Request::class);
    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', 'Andre Andre Gil')
        ->toHaveProperty('status', 200)
        ->and($calledTimes)
        ->toMatchArray([
            'firstName' => 1,
            'lastName' => 1,
            'user' => 1,
        ]);
})->group('di', 'inject');

test('Unable to find injectable dependency', function () {
    $endpoint = new Endpoint('POST', '/inject', function (#[Inject] string $notFound) {
        return $notFound;
    });
    $req = Mockery::mock(WP_REST_Request::class);
    expect($endpoint->callback($req))
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('code', 500)
        ->toHaveProperty('message', 'Injectable not found for parameter notFound in route /inject')
        ->toHaveProperty('data', ['status' => 500]);
})->group('di', 'inject');

test('Infinite injectable loop', function () {
    $endpoint = new Endpoint('POST', '/inject', function (#[Inject] string $user) {
        return $user;
    });
    $endpoint
        ->getInvoker()
        ->setInjectables([
            'user' => fn (#[Inject] string $user) => $user,
        ]);
    $req = Mockery::mock(WP_REST_Request::class);
    expect($endpoint->callback($req))
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('code', 500)
        ->toHaveProperty('message', 'Infinite injectables loop in route /inject')
        ->toHaveProperty('data', ['status' => 500]);
})->group('di', 'inject');

// WordPress resources

test('Static dependencies', function () {
    $req = Mockery::mock(WP_REST_Request::class);
    $endpoint = new Endpoint('GET', '/static', fn () => true);
    $handler = function (WP_REST_Request $request, WP_REST_Response $response, Endpoint $currentEndpoint) use (
        $req,
        $endpoint,
    ) {
        expect($request)->toBe($req)->and($currentEndpoint)->toBe($endpoint);

        $response->set_status(204);
    };
    Helpers::setNonPublicClassProperty($endpoint, 'handler', $handler);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', null)
        ->toHaveProperty('status', 204);
})->group('di', 'static');

// Request payload

test('Validates dependencies', function () {
    $endpoint = new Endpoint(
        'POST',
        '/validation/(?P<id>[\\d]+)',
        #[CallConfigs(strict: false)]
        function (int $id, Post $post, $anyValue) {
            return [
                'id' => $id,
                'post' => $post->toDict(),
                'anyValue' => $anyValue,
            ];
        },
    );
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('get_url_params')->andReturn(['id' => '15']);
    $req->allows('get_query_params')->andReturn(['anyValue' => 'My value']);
    $req->allows('is_json_content_type')->andReturn(true);
    $req->allows('get_json_params')->andReturn([
        'ID' => 10,
        'post_author' => 1,
        'post_title' => 'My title',
        'post_status' => 'publish',
        'post_type' => 'post',
    ]);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('status', 200)
        ->toHaveProperty('data', [
            'id' => 15,
            'post' => [
                'id' => 10,
                'postAuthor' => 1,
                'postTitle' => 'My title',
                'postStatus' => 'publish',
                'postType' => 'post',
            ],
            'anyValue' => 'My value',
        ]);
})->group('di', 'validation');

test('Hydrates a BaseModel parameter from the request body', function () {
    $endpoint = new Endpoint('POST', '/validation', function (Post $post) {
        return $post->toDict(useAlias: true);
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('is_json_content_type')->andReturn(false);
    $req->allows('get_body_params')->andReturn([
        'post_author' => '15',
        'post_title' => 'My title',
        'post_status' => 'publish',
    ]);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [
            'ID' => null,
            'post_author' => 15,
            'post_title' => 'My title',
            'post_status' => 'publish',
            'post_type' => null,
        ]);
})->group('di', 'validation');

test('Hydrates an optional BaseModel parameter', function () {
    $endpoint = new Endpoint('POST', '/validation', fn (?Post $post = null) => $post?->postTitle ?? 'No payload');
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('is_json_content_type')->andReturn(true);
    $req->allows('get_json_params')->andReturn([
        'post_author' => '15',
        'post_title' => 'My title',
        'post_status' => 'publish',
    ]);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', 'My title');
})->group('di', 'validation');

test('Reports a class type-hint it cannot hydrate', function () {
    $endpoint = new Endpoint('POST', '/validation', fn (\stdClass $payload) => $payload);
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('is_json_content_type')->andReturn(true);
    $req->allows('get_json_params')->andReturn(['name' => 'Andre']);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('data', [
            'status' => 422,
            'errors' => [[
                'field' => 'payload',
                'reason' => 'Unable to hydrate payload: class type-hints must extend Attributes\Strictify\BaseModel',
            ]],
        ]);
})->group('di', 'validation');

// Options

test('Load parameters from their respective options', function (int|array $post) {
    $endpoint = new Endpoint('POST', '/lazyload', function (#[Header] string $userIds, #[Json] int|Post $post) {
        return [
            'userIds' => $userIds,
            'post' => is_int($post) ? $post : $post->toDict(),
        ];
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('get_headers')->andReturn(['userIds' => '10,20,30']);
    $req->allows('get_header')->with('userIds')->andReturn('10,20,30');
    $req->allows('get_json_params')->andReturn(is_int($post) ? ['post' => $post] : $post);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('status', 200)
        ->toHaveProperty('data', [
            'userIds' => '10,20,30',
            'post' => is_int($post)
                ? $post
                : [
                    'id' => null,
                    'postAuthor' => 11,
                    'postTitle' => 'My first post',
                    'postStatus' => 'publish',
                    'postType' => null,
                ],
        ]);
})
    ->with([1, [['post_author' => 11, 'post_title' => 'My first post', 'post_status' => 'publish']]])
    ->group('di', 'lazyload', 'options');

test('Unable to find parameter', function () {
    $endpoint = new Endpoint('POST', '/lazyload', function (#[Query] string|int $missing) {
        return $missing;
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('get_query_params')->andReturn(['hello' => 10]);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('code', 422)
        ->toHaveProperty('data', [
            'status' => 422,
            'errors' => [
                ['field' => 'missing', 'reason' => 'Field is required'],
            ],
        ]);
})->group('di', 'lazyload');

test('Rejects a request value that does not match the type-hint', function () {
    $endpoint = new Endpoint('GET', '/lazyload', fn (#[Query] int $id) => $id);
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('get_query_params')->andReturn(['id' => '10']);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('data', [
            'status' => 422,
            'errors' => [['field' => 'id', 'reason' => 'Must be integer']],
        ]);
})->group('di', 'lazyload');

test('Coerces a request value when the handler is not strict', function () {
    $endpoint = new Endpoint('GET', '/lazyload', #[CallConfigs(strict: false)] fn (#[Query] int $id) => $id);
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('get_query_params')->andReturn(['id' => '10']);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', 10);
})->group('di', 'lazyload');

test('Uses the default value of a missing parameter', function () {
    $endpoint = new Endpoint('POST', '/lazyload', fn (#[Query] int $missing = 10) => $missing);
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('get_query_params')->andReturn(['hello' => 10]);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', 10);
})->group('di', 'lazyload');

test('Resolves a parameter by its call configs alias generator', function () {
    $endpoint = new Endpoint(
        'POST',
        '/lazyload',
        #[CallConfigs(aliasGenerator: 'snake')] fn (#[Query] int $postId) => $postId,
    );
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('get_query_params')->andReturn(['post_id' => 10]);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', 10);
})->group('di', 'lazyload');

test('Resolves a parameter by its alias', function () {
    $endpoint = new Endpoint('POST', '/lazyload', fn (#[Query, Alias('post_id')] int $postId) => $postId);
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('get_query_params')->andReturn(['post_id' => 10]);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', 10);
})->group('di', 'lazyload');

// LazyLoadParameters

test('Reports a parameter the request holds nothing for', function () {
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('get_url_params')->andReturn([]);
    $req->allows('get_query_params')->andReturn([]);
    $parameters = new LazyLoadParameters(['request' => $req], new Invoker);
    $parameter = (new ReflectionFunction(fn (int $first) => $first))->getParameters()[0];

    expect(fn () => $parameters->get('first', $parameter))
        ->toThrow(NotFoundException::class);
})->group('di', 'lazyload');

test('Leaves model properties to the payload', function () {
    $req = Mockery::mock(WP_REST_Request::class);
    $parameters = new LazyLoadParameters(['request' => $req], new Invoker);
    $property = new ReflectionProperty(Post::class, 'postTitle');
    $parameter = (new ReflectionFunction(fn (int $first) => $first))->getParameters()[0];

    expect(fn () => $parameters->get('post_title', $property))
        ->toThrow(NotFoundException::class)
        ->and(fn () => $parameters->get(0, $parameter))
        ->toThrow(NotFoundException::class);
})->group('di', 'lazyload');

test('Resolves the WordPress resources it was given', function () {
    $req = Mockery::mock(WP_REST_Request::class);
    $parameters = new LazyLoadParameters(['request' => $req], new Invoker);
    $parameter = (new ReflectionFunction(fn (WP_REST_Request $request) => $request))->getParameters()[0];

    expect($parameters->get('request', $parameter))->toBe($req);
})->group('di', 'lazyload');
