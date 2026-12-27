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
use Attributes\Strictify\Depends;
use Attributes\Strictify\Fields\Alias;
use Attributes\Wp\FastEndpoints\DI\LazyLoadParameters;
use Attributes\Wp\FastEndpoints\Endpoint;
use Attributes\Wp\FastEndpoints\Helpers\WpError;
use Attributes\Wp\FastEndpoints\Options\Header;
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
    Depends::cacheScope(per: 'run');
    Depends::cacheClear();
    Functions\when('__')->returnArg();
    Monkey\setUp();
});

afterEach(function () {
    Monkey\tearDown();
});

mutates(LazyLoadParameters::class);

// Dependencies

test('Injects dependencies', function () {
    $endpoint = new Endpoint('POST', '/inject', function (
        #[Depends]
        string $user,
        #[Depends, Alias('getFirstName')]
        string $firstName,
    ) {
        return "$firstName $user";
    });
    $endpoint->setDefinitions([
        'getFirstName' => fn () => 'Andre',
        'getLastName' => fn () => 'Gil',
        'user' => fn (
            #[Depends, Alias('getFirstName')]
            string $firstName,
            #[Depends, Alias('getLastName')]
            string $lastName,
        ) => "$firstName $lastName",
    ]);
    $req = Mockery::mock(WP_REST_Request::class);
    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', 'Andre Andre Gil')
        ->toHaveProperty('status', 200);
})->group('di', 'depends');

test('Builds a cached dependency once', function () {
    $endpoint = new Endpoint('POST', '/inject', function (
        #[Depends(useCache: true), Alias('getFirstName')]
        string $firstName,
        #[Depends(useCache: true)]
        string $user,
    ) {
        return "$firstName $user";
    });
    $calledTimes = ['firstName' => 0, 'lastName' => 0, 'user' => 0];
    $endpoint->setDefinitions([
        'getFirstName' => function () use (&$calledTimes) {
            $calledTimes['firstName']++;

            return 'Andre';
        },
        'getLastName' => function () use (&$calledTimes) {
            $calledTimes['lastName']++;

            return 'Gil';
        },
        'user' => function (
            #[Depends(useCache: true), Alias('getFirstName')]
            string $firstName,
            #[Depends(useCache: true), Alias('getLastName')]
            string $lastName,
        ) use (&$calledTimes) {
            $calledTimes['user']++;

            return "$firstName $lastName";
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
})->group('di', 'depends');

test('Builds a dependency once per request', function () {
    Depends::cacheScope(per: 'request');
    $builds = 0;
    $endpoint = new Endpoint('GET', '/inject', fn (#[Depends(useCache: true)] int $next) => $next);
    $endpoint->setDefinitions([
        'next' => function () use (&$builds) {
            $builds++;

            return $builds;
        },
    ]);
    $endpoint->permission(fn (#[Depends] int $next) => true);

    $req = Mockery::mock(WP_REST_Request::class);
    expect($endpoint->permissionCallback($req))
        ->toBeTrue()
        ->and($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', 1)
        ->and($builds)
        ->toBe(1);
})->group('di', 'depends');

test('Injects dependencies in permission handlers', function () {
    $endpoint = new Endpoint('GET', '/inject', fn () => true);
    $endpoint->setDefinitions(['allowed' => fn () => true]);
    $endpoint->permission(fn (#[Depends] bool $allowed) => $allowed);

    $req = Mockery::mock(WP_REST_Request::class);
    expect($endpoint->permissionCallback($req))->toBeTrue();
})->group('di', 'depends');

test('Reports a dependency the router does not hold', function () {
    $endpoint = new Endpoint('POST', '/inject', function (#[Depends] string $notFound) {
        return $notFound;
    });
    $req = Mockery::mock(WP_REST_Request::class);
    expect($endpoint->callback($req))
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('data', [
            'status' => 422,
            'errors' => ['notFound' => ['Field is required']],
        ]);
})->group('di', 'depends');

test('Stops a cycle of dependencies', function () {
    $endpoint = new Endpoint('POST', '/inject', function (#[Depends] string $user) {
        return $user;
    });
    $endpoint->setDefinitions([
        'user' => fn (#[Depends] string $user) => $user,
    ]);
    $req = Mockery::mock(WP_REST_Request::class);
    expect($endpoint->callback($req))
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('code', 500)
        ->toHaveProperty('data', ['status' => 500]);
})->group('di', 'depends');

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
                'postAuthor' => 1,
                'postTitle' => 'My title',
                'postStatus' => 'publish',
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
            'post_author' => 15,
            'post_title' => 'My title',
            'post_status' => 'publish',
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
            'errors' => [
                'payload' => ['Unable to hydrate payload: class type-hints must extend Attributes\Strictify\BaseModel'],
            ],
        ]);
})->group('di', 'validation');

// Options

test('Load parameters from their respective options', function () {
    $endpoint = new Endpoint('POST', '/lazyload', function (#[Header] string $userIds, #[Json] int $post) {
        return [
            'userIds' => $userIds,
            'post' => $post,
        ];
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('get_header')->with('userIds')->andReturn('10,20,30');
    $req->allows('get_json_params')->andReturn(['post' => 1]);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('status', 200)
        ->toHaveProperty('data', [
            'userIds' => '10,20,30',
            'post' => 1,
        ]);
})->group('di', 'lazyload', 'options');

test('Resolves the header the option name declares', function () {
    $endpoint = new Endpoint('GET', '/lazyload', fn (#[Header('x-token')] string $token) => $token);
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('get_header')->with('x-token')->andReturn('secret');

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('status', 200)
        ->toHaveProperty('data', 'secret');
})->group('di', 'lazyload', 'options');

test('Rejects an option attribute on a class type-hint', function () {
    $endpoint = new Endpoint('POST', '/lazyload', fn (#[Json] Post $post) => $post->toDict());
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('get_json_params')->andReturn(['post_title' => 'My first post']);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('code', 422)
        ->toHaveProperty('data', [
            'status' => 422,
            'errors' => [
                'post' => [
                    'Option attributes read a single entry of the request into a built-in type-hint. '
                        .'Drop the option attribute to hydrate the parameter from the request payload.',
                ],
            ],
        ]);
})->group('di', 'lazyload', 'options');

test('Hydrates the model arm of a union type hint', function () {
    $endpoint = new Endpoint('POST', '/lazyload', fn (int|Post $post) => is_int($post) ? $post : $post->toDict());
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('get_url_params')->andReturn([]);
    $req->allows('get_query_params')->andReturn([]);
    $req->allows('is_json_content_type')->andReturn(true);
    $req->allows('get_json_params')->andReturn([
        'post_author' => 11,
        'post_title' => 'My first post',
        'post_status' => 'publish',
    ]);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [
            'postAuthor' => 11,
            'postTitle' => 'My first post',
            'postStatus' => 'publish',
        ]);
})->group('di', 'lazyload');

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
                'missing' => ['Must be integer or string'],
            ],
        ]);
})->group('di', 'lazyload');

test('Rejects a request value that does not match the type-hint when strict', function () {
    $endpoint = new Endpoint('GET', '/lazyload', #[CallConfigs(strict: true)] fn (#[Query] int $id) => $id);
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('get_query_params')->andReturn(['id' => '10']);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('data', [
            'status' => 422,
            'errors' => ['id' => ['Must be integer']],
        ]);
})->group('di', 'lazyload');

test('Coerces a request value by default', function () {
    $endpoint = new Endpoint('GET', '/lazyload', fn (#[Query] int $id) => $id);
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('get_query_params')->andReturn(['id' => '10']);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', 10);
})->group('di', 'lazyload');

test('Uses the default value of a missing parameter', function () {
    $endpoint = new Endpoint('POST', '/lazyload', fn (int $missing = 10) => $missing);
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('get_url_params')->andReturn([]);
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
    $parameters = new LazyLoadParameters(['request' => $req]);
    $parameter = (new ReflectionFunction(fn (int $first) => $first))->getParameters()[0];

    expect($parameters->has('first', $parameter))->toBeFalse();
})->group('di', 'lazyload');

test('Leaves model properties to the payload', function () {
    $req = Mockery::mock(WP_REST_Request::class);
    $parameters = new LazyLoadParameters(['request' => $req]);
    $property = new ReflectionProperty(Post::class, 'postTitle');
    $parameter = (new ReflectionFunction(fn (int $first) => $first))->getParameters()[0];

    expect($parameters->has('post_title', $property))
        ->toBeFalse()
        ->and($parameters->has(0, $parameter))
        ->toBeFalse();
})->group('di', 'lazyload');

test('Resolves the WordPress resources it was given', function () {
    $req = Mockery::mock(WP_REST_Request::class);
    $parameters = new LazyLoadParameters(['request' => $req]);
    $parameter = (new ReflectionFunction(fn (WP_REST_Request $request) => $request))->getParameters()[0];

    expect($parameters->has('request', $parameter))
        ->toBeTrue()
        ->and($parameters->get('request', $parameter))
        ->toBe($req);
})->group('di', 'lazyload');

test('Caches the resolved value so get() does not look up again', function () {
    $req = Mockery::mock(WP_REST_Request::class);
    $req->expects('get_url_params')->once()->andReturn(['id' => '10']);
    $req->expects('get_query_params')->once()->andReturn([]);
    $parameters = new LazyLoadParameters(['request' => $req]);
    $parameter = (new ReflectionFunction(fn (int $id) => $id))->getParameters()[0];

    expect($parameters->has('id', $parameter))
        ->toBeTrue()
        ->and($parameters->get('id', $parameter))
        ->toBe('10');
})->group('di', 'lazyload');

test('Re-resolves in get() when caching is disabled', function () {
    $req = Mockery::mock(WP_REST_Request::class);
    $req->expects('get_url_params')->twice()->andReturn(['id' => '10']);
    $req->expects('get_query_params')->twice()->andReturn([]);
    $parameters = new LazyLoadParameters(['request' => $req], cache: false);
    $parameter = (new ReflectionFunction(fn (int $id) => $id))->getParameters()[0];

    expect($parameters->has('id', $parameter))
        ->toBeTrue()
        ->and($parameters->get('id', $parameter))
        ->toBe('10');
})->group('di', 'lazyload');

test('Answers has() from the cache on a second call', function () {
    $req = Mockery::mock(WP_REST_Request::class);
    $req->expects('get_url_params')->once()->andReturn(['id' => '10']);
    $req->expects('get_query_params')->once()->andReturn([]);
    $parameters = new LazyLoadParameters(['request' => $req]);
    $parameter = (new ReflectionFunction(fn (int $id) => $id))->getParameters()[0];

    expect($parameters->has('id', $parameter))
        ->toBeTrue()
        ->and($parameters->has('id', $parameter))
        ->toBeTrue()
        ->and($parameters->get('id', $parameter))
        ->toBe('10');
})->group('di', 'lazyload');

test('Same alias with different type-hints resolve from different sources', function () {
    $req = Mockery::mock(WP_REST_Request::class);
    $req->allows('get_url_params')->andReturn(['data' => 'from query']);
    $req->allows('get_query_params')->andReturn([]);
    $req->allows('is_json_content_type')->andReturn(true);
    $req->allows('get_json_params')->andReturn([
        'post_author' => 1,
        'post_title' => 'My title',
        'post_status' => 'publish',
    ]);
    $parameters = new LazyLoadParameters(['request' => $req]);

    $params = (new ReflectionFunction(
        fn (#[Alias('data')] string $foo, #[Alias('data')] Post $bar) => null,
    ))->getParameters();

    // $foo (built-in) reads the single url/query entry named after the alias
    expect($parameters->has('data', $params[0]))
        ->toBeTrue()
        ->and($parameters->get('data', $params[0]))
        ->toBe('from query');

    // $bar (class) reads the whole json payload, not the cached url/query entry
    expect($parameters->has('data', $params[1]))
        ->toBeTrue()
        ->and($parameters->get('data', $params[1]))
        ->toBe([
            'post_author' => 1,
            'post_title' => 'My title',
            'post_status' => 'publish',
        ]);
})->group('di', 'lazyload');
