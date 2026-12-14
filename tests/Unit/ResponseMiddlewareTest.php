<?php

/**
 * Holds tests for the ResponseMiddleware class.
 *
 * @since 1.0.0
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Tests\Unit\Schemas;

use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Fields\Sequence;
use Attributes\Wp\FastEndpoints\Endpoint;
use Attributes\Wp\FastEndpoints\Helpers\WpError;
use Attributes\Wp\FastEndpoints\Middlewares\ResponseMiddleware;
use Attributes\Wp\FastEndpoints\Tests\Models\Post;
use Attributes\Wp\FastEndpoints\Tests\Models\Status;
use Attributes\Wp\FastEndpoints\Tests\Models\Type;
use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use DateTime;
use Mockery;
use stdClass;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

use function Attributes\Strictify\validate;

beforeEach(function () {
    Functions\when('__')->returnArg();
    Monkey\setUp();
});

afterEach(function () {
    Monkey\tearDown();
});

// returns

mutates(ResponseMiddleware::class);

test('Retrieves a single post', function () {
    $endpoint = new Endpoint('POST', '/returns/single', function () {
        return [
            'ID' => 10,
            'password' => 'ignored',
            'post_author' => 15,
            'post_title' => 'Hello World',
            'post_status' => 'publish',
            'post_type' => 'post',
        ];
    });
    $endpoint->returns(Post::class);

    $req = Mockery::mock(WP_REST_Request::class);
    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('status', 200)
        ->toHaveProperty('data', [
            'ID' => 10,
            'post_author' => 15,
            'post_title' => 'Hello World',
            'post_status' => 'publish',
            'post_type' => 'post',
        ]);
})->group('response', 'middleware');

test('Keeps the nulls of the fields the handler left unset', function () {
    $endpoint = new Endpoint('POST', '/returns/nulls', fn () => [
        'post_author' => 15,
        'post_title' => 'Hello World',
        'post_status' => 'publish',
    ]);
    $endpoint->returns(Post::class);

    $req = Mockery::mock(WP_REST_Request::class);
    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [
            'ID' => null,
            'post_author' => 15,
            'post_title' => 'Hello World',
            'post_status' => 'publish',
            'post_type' => null,
        ]);
})->group('response', 'middleware');

test('Retrieves multiple posts', function () {
    $endpoint = new Endpoint('GET', '/returns/multiple', function () {
        $allPosts = [];
        for ($i = 0; $i < 3; $i++) {
            $allPosts[] = [
                'ID' => 10 + $i,
                'password' => 'ignored',
                'post_author' => 15 + $i,
                'post_title' => 'Hello World',
                'post_status' => 'publish',
                'post_type' => 'post',
            ];
        }

        return ['posts' => $allPosts];
    });
    $endpoint->returns(new class extends BaseModel {
        #[Sequence(Post::class)]
        public array $posts;
    });

    $req = Mockery::mock(WP_REST_Request::class);
    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('status', 200)
        ->toHaveProperty('data', [
            'posts' => [
                [
                    'ID' => 10,
                    'post_author' => 15,
                    'post_title' => 'Hello World',
                    'post_status' => 'publish',
                    'post_type' => 'post',
                ],
                [
                    'ID' => 11,
                    'post_author' => 16,
                    'post_title' => 'Hello World',
                    'post_status' => 'publish',
                    'post_type' => 'post',
                ],
                [
                    'ID' => 12,
                    'post_author' => 17,
                    'post_title' => 'Hello World',
                    'post_status' => 'publish',
                    'post_type' => 'post',
                ],
            ],
        ]);
})->group('response', 'middleware');

test('Retrieves data from to_array function', function () {
    $endpoint = new Endpoint('GET', '/returns/to_array', function () {
        $newPost = new class extends Post {
            public function to_array(): array
            {
                return [
                    'ID' => 10,
                    'post_author' => 15,
                    'post_title' => 'This is from to_array',
                    'post_status' => 'draft',
                    'post_type' => 'page',
                ];
            }
        };
        $newPost->postAuthor = 0;
        $newPost->postType = Type::POST;
        $newPost->postTitle = 'Title';
        $newPost->postStatus = Status::PRIVATE;

        return $newPost;
    });
    $endpoint->returns(Post::class);

    $req = Mockery::mock(WP_REST_Request::class);
    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('status', 200)
        ->toHaveProperty('data', [
            'ID' => 10,
            'post_author' => 15,
            'post_title' => 'This is from to_array',
            'post_status' => 'draft',
            'post_type' => 'page',
        ]);
})->group('response', 'middleware');

test('Serializes a model instance returned by the handler', function () {
    $endpoint = new Endpoint('GET', '/returns/model', function () {
        return validate([
            'ID' => 10,
            'post_author' => 15,
            'post_title' => 'Hello World',
            'post_status' => 'publish',
            'post_type' => 'post',
        ], new Post);
    });
    $endpoint->returns(Post::class);

    $req = Mockery::mock(WP_REST_Request::class);
    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('status', 200)
        ->toHaveProperty('data', [
            'ID' => 10,
            'post_author' => 15,
            'post_title' => 'Hello World',
            'post_status' => 'publish',
            'post_type' => 'post',
        ]);
})->group('response', 'middleware');

test('Leaves data untouched when the schema is not a model', function () {
    $endpoint = new Endpoint('GET', '/returns/plain', fn () => ['custom' => 'data']);
    $endpoint->returns(new stdClass);

    $req = Mockery::mock(WP_REST_Request::class);
    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', ['custom' => 'data']);
})->group('response', 'middleware');

test('Ignores response validation via early return', function (mixed $earlyResponse) {
    $earlyResponse = match ($earlyResponse) {
        'response' => new WP_REST_Response(status: 204),
        'error' => new WP_Error(code: 404, message: 'Not Found'),
        default => $earlyResponse,
    };
    $endpoint = new Endpoint('POST', '/returns', function () use ($earlyResponse) {
        return $earlyResponse;
    });
    $endpoint->returns(Post::class);

    $req = Mockery::mock(WP_REST_Request::class);
    expect($endpoint->callback($req))->toBe($earlyResponse);
})
    ->with(['response', 'error'])
    ->group('response', 'middleware');

test('Ignores response validation via hook', function (mixed $earlyResponse) {
    $earlyResponse = match ($earlyResponse) {
        'response' => new WP_REST_Response(status: 204),
        'error' => new WP_Error(code: 404, message: 'Not Found'),
        default => $earlyResponse,
    };
    Filters\expectApplied('fastendpoints_response_data')->andReturn($earlyResponse);
    $req = Mockery::mock(WP_REST_Request::class);
    $res = Mockery::mock(WP_REST_Response::class);
    $res->expects()->get_data()->andReturn([1, 2, 3, 4]);

    $responseMiddleware = new ResponseMiddleware(Post::class);
    $result = $responseMiddleware->onResponse($req, $res);
    expect($result)->toBe($earlyResponse);
})
    ->with(['response', 'error'])
    ->group('response', 'middleware');

test('Invalid response data', function (mixed $invalidData) {
    $invalidData = $invalidData === 'datetime' ? new DateTime : $invalidData;
    $endpoint = new Endpoint('GET', '/returns/invalid', function () use ($invalidData) {
        return $invalidData;
    });
    $endpoint->returns(Post::class);

    $req = Mockery::mock(WP_REST_Request::class);
    $errorMessage = is_object($invalidData) || is_array($invalidData)
        ? 'Invalid response'
        : 'Invalid response data. Expected \'array\' or \'object\' but '.gettype($invalidData).' given.';
    expect($endpoint->callback($req))
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('code', 500)
        ->toHaveProperty('message', $errorMessage);
})
    ->with([true, false, null, 'yup', [['ID' => 10]], 'datetime'])
    ->group('response', 'middleware');

test('Response data not matching the schema', function () {
    Filters\expectApplied('fastendpoints_response_data')->andReturnFirstArg();
    Filters\expectApplied('fastendpoints_response_error')->once()->andReturnFirstArg();
    $req = Mockery::mock(WP_REST_Request::class);
    $res = Mockery::mock(WP_REST_Response::class);
    $res->expects()->get_data()->andReturn(['ID' => 10]);

    $responseMiddleware = new ResponseMiddleware(Post::class);
    $result = $responseMiddleware->onResponse($req, $res);
    expect($result)
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('code', 500)
        ->toHaveProperty('message', 'Invalid response')
        ->and($result->data['status'])
        ->toBe(500)
        ->and($result->data['errors'])
        ->toBe([
            ['field' => 'post_author', 'reason' => 'Field is required'],
            ['field' => 'post_title', 'reason' => 'Field is required'],
            ['field' => 'post_status', 'reason' => 'Field is required'],
        ]);
})->group('response', 'middleware');
