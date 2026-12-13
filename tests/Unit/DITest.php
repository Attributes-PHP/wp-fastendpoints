<?php

/**
 * Holds tests for the Endpoint class.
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
use Attributes\Strictify\Fields\Constraint;
use Attributes\Strictify\Fields\Constraints\Positive;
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
use TypeError;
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

// Inject parameter resolver

mutates(
    Invoker::class,
    LazyLoadParameters::class,
);

#[\Attribute(\Attribute::TARGET_PARAMETER)]
class AlwaysFailsConstraint implements Constraint
{
    public function validate(mixed $value): bool
    {
        return false;
    }

    public function message(): string
    {
        return 'Always fails';
    }
}

test('Inject dependencies', function () {
    $endpoint = new Endpoint('POST', '/inject', function (
        #[Inject]
        string $user,
    ) {
        return $user;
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
        ->toHaveProperty('data', 'Andre Gil')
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

// Static parameter resolver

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

// Validation parameter resolver

test('Validates dependencies', function () {
    $endpoint = new Endpoint('POST', '/validation/(?P<id>[\\d]+)', function (int $id, Post $post, $anyValue) {
        return [
            'id' => $id,
            'post' => $post->toDict(useAlias: true, includeNulls: false),
            'anyValue' => $anyValue,
        ];
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->expects()->get_url_params()->times(2)->andReturn(['id' => 15]);
    $req->expects()->get_query_params()->andReturn(['anyValue' => 'My value']);
    $req->expects()->is_json_content_type()->andReturn(true);
    $req
        ->expects()
        ->get_json_params()
        ->andReturn([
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
                'ID' => 10,
                'post_author' => 1,
                'post_title' => 'My title',
                'post_status' => 'publish',
                'post_type' => 'post',
            ],
            'anyValue' => 'My value',
        ]);
})->group('di', 'validation');

// Lazy load parameters

test('Load parameters from respective options', function (int|array $post) {
    $endpoint = new Endpoint('POST', '/lazyload', function (#[Header] array $userIds, #[Json] int|Post $post) {
        return [
            'userIds' => $userIds,
            'post' => is_int($post) ? $post : $post->toDict(useAlias: true, includeNulls: false),
        ];
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->expects()->get_headers()->andReturn(['userIds' => '10,20,30']);
    $req->expects()->get_header('userIds')->andReturn('10,20,30');
    $req
        ->expects()
        ->get_json_params()
        ->andReturn(is_int($post) ? ['post' => $post] : $post);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('status', 200)
        ->toHaveProperty('data', [
            'userIds' => ['10', '20', '30'],
            'post' => $post,
        ]);
})
    ->with([1, [['post_author' => 11, 'post_title' => 'My first post', 'post_status' => 'publish']]])
    ->group('di', 'lazyload', 'options');

test('Unable to find parameter', function () {
    $endpoint = new Endpoint('POST', '/lazyload', function (#[Query] string|int $missing) {
        return $missing;
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->expects()->get_query_params()->andReturn(['hello' => 10]);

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

test('Invalid model payload returns 422 with field errors', function () {
    $endpoint = new Endpoint('POST', '/validation', function (Post $post) {
        return $post->toDict(useAlias: true, includeNulls: false);
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->expects()->is_json_content_type()->andReturn(true);
    $req
        ->expects()
        ->get_json_params()
        ->andReturn(['ID' => -1, 'post_title' => 'My title']);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('code', 422)
        ->toHaveProperty('message', 'Invalid data')
        ->toHaveProperty('data', [
            'status' => 422,
            'errors' => [
                ['field' => 'post.ID', 'reason' => 'Must be a positive number'],
                ['field' => 'post.post_author', 'reason' => 'Field is required'],
                ['field' => 'post.post_status', 'reason' => 'Field is required'],
            ],
        ]);
})->group('di', 'validation');

test('Invalid union model payload prefixes field errors with the parameter name', function () {
    $endpoint = new Endpoint('POST', '/lazyload', function (#[Json] int|Post $post) {
        return is_int($post) ? $post : $post->toDict(useAlias: true, includeNulls: false);
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req
        ->expects()
        ->get_json_params()
        ->andReturn(['post_author' => -1, 'post_title' => 'My title']);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('code', 422)
        ->toHaveProperty('data', [
            'status' => 422,
            'errors' => [
                ['field' => 'post.post_author', 'reason' => 'Must be a positive number'],
                ['field' => 'post.post_status', 'reason' => 'Field is required'],
            ],
        ]);
})->group('di', 'validation', 'lazyload');

test('Scalar-model union handlers fall back to declared defaults and required errors', function (
    array $json,
    array $query,
    mixed $expected,
) {
    $endpoint = new Endpoint('POST', '/lazyload', function (
        #[Json]
        int|Post $post,
        int $required,
        string $note = 'default-note',
    ) {
        return ['post' => is_int($post) ? $post : 'model', 'required' => $required, 'note' => $note];
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->shouldReceive('is_json_content_type')->andReturn(true);
    $req->shouldReceive('get_json_params')->andReturn($json);
    $req->shouldReceive('get_url_params')->andReturn([]);
    $req->shouldReceive('get_query_params')->andReturn($query);

    $result = $endpoint->callback($req);
    if ($result instanceof WpError) {
        expect($result)
            ->toHaveProperty('code', 422)
            ->toHaveProperty('data', ['status' => 422, 'errors' => $expected]);
    } else {
        expect($result)
            ->toBeInstanceOf(WP_REST_Response::class)
            ->toHaveProperty('data', $expected);
    }
})->with([
    'missing required param' => [
        ['post_author' => 1, 'post_title' => 'T', 'post_status' => 'publish'],
        [],
        [['field' => 'required', 'reason' => 'Field is required']],
    ],
    'defaults apply' => [
        ['post_author' => 1, 'post_title' => 'T', 'post_status' => 'publish'],
        ['required' => '3'],
        ['post' => 'model', 'required' => 3, 'note' => 'default-note'],
    ],
])->group('di', 'validation', 'lazyload');

test('Hydrates model from body params when the request is not json', function () {
    $endpoint = new Endpoint('POST', '/validation', function (Post $post) {
        return $post->toDict(useAlias: true, includeNulls: false);
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->expects()->is_json_content_type()->andReturn(false);
    $req
        ->expects()
        ->get_body_params()
        ->andReturn([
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
            'ID' => 10,
            'post_author' => 1,
            'post_title' => 'My title',
            'post_status' => 'publish',
            'post_type' => 'post',
        ]);
})->group('di', 'validation');

test('Non-model class parameter receives the raw payload', function () {
    $endpoint = new Endpoint('POST', '/raw', fn () => null);
    $req = Mockery::mock(WP_REST_Request::class);
    $req->expects()->is_json_content_type()->andReturn(true);
    $req->expects()->get_json_params()->andReturn(['a' => 1]);

    expect(fn () => $endpoint->getInvoker()->call(
        fn (\ArrayObject $payload) => $payload,
        ['request' => $req, 'endpoint' => $endpoint],
    ))
        ->toThrow(TypeError::class);
})->group('di', 'validation');

test('Uses the default value when the parameter is missing', function () {
    $endpoint = new Endpoint('GET', '/default', function (int $page = 5) {
        return $page;
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->shouldReceive('get_url_params')->andReturn([]);
    $req->shouldReceive('get_query_params')->andReturn([]);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', 5);
})->group('di', 'static');

test('Resolves parameter value via its Alias attribute', function () {
    $endpoint = new Endpoint('GET', '/alias', function (#[Query, Alias('post-id')] int $postId) {
        return $postId;
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->expects()->get_query_params()->andReturn(['post-id' => '10e1']);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', 100);
})->group('di', 'options');

test('Resolves parameter values via the CallConfigs snake aliasGenerator', function () {
    $endpoint = new Endpoint('GET', '/snake', #[CallConfigs(aliasGenerator: 'snake')]
    function (
        #[Query]
        int $postId,
        #[Query]
        array $allPosts = [],
    ) {
        return ['post_id' => $postId, 'all_posts' => $allPosts];
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->shouldReceive('get_query_params')->andReturn(['post_id' => '10e1', 'all_posts' => '10,20,30']);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [
            'post_id' => 100,
            'all_posts' => ['10', '20', '30'],
        ]);
})->group('di', 'options');

test('generatedName derives the field name from the callable CallConfigs', function () {
    $endpoint = new Endpoint('GET', '/gen', fn () => null);
    $mk = static fn (ReflectionFunction $ref) => new class(
        ['request' => Mockery::mock(WP_REST_Request::class), 'endpoint' => $endpoint],
        $ref,
        new Invoker,
    ) extends LazyLoadParameters {
        public function nameOf(\ReflectionParameter $parameter): string
        {
            return $this->generatedName($parameter);
        }
    };

    $ref = new ReflectionFunction(#[CallConfigs(aliasGenerator: 'snake')] fn (int $postId) => $postId);
    expect($mk($ref)->nameOf($ref->getParameters()[0]))->toBe('post_id');

    $ref = new ReflectionFunction(#[CallConfigs(aliasGenerator: 'camel')] fn (int $post_id) => $post_id);
    expect($mk($ref)->nameOf($ref->getParameters()[0]))->toBe('postId');

    $ref = new ReflectionFunction(#[CallConfigs(aliasGenerator: 'pascal')] fn (int $post_id) => $post_id);
    expect($mk($ref)->nameOf($ref->getParameters()[0]))->toBe('PostId');

    $ref = new ReflectionFunction(#[CallConfigs(aliasGenerator: 'kebab')] fn (int $postId) => $postId);
    expect($mk($ref)->nameOf($ref->getParameters()[0]))->toBe('post-id');

    $ref = new ReflectionFunction(#[CallConfigs(strict: false)] fn (int $postId) => $postId);
    expect($mk($ref)->nameOf($ref->getParameters()[0]))->toBe('postId');

    $ref = new ReflectionFunction(fn (int $postId) => $postId);
    expect($mk($ref)->nameOf($ref->getParameters()[0]))->toBe('postId');
})->group('di', 'options');

test('Scalar-model union handler resolves CallConfigs snake keys', function () {
    $endpoint = new Endpoint('POST', '/lazyload', #[CallConfigs(aliasGenerator: 'snake')]
    function (#[Json] int|Post $postId) {
        return is_int($postId) ? $postId : 'model';
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->shouldReceive('is_json_content_type')->andReturn(true);
    $req->shouldReceive('get_json_params')->andReturn(['post_id' => 5]);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', 5);
})->group('di', 'options', 'lazyload');

test('CallConfigs aliasGenerator variants derive the lookup key', function () {
    $cases = [
        'snake' => ['snake', 'post_id'],
        'camel' => ['camel', 'postId'],
        'pascal' => ['pascal', 'PostId'],
        'kebab' => ['kebab', 'post-id'],
    ];

    foreach ($cases as $generator => [, $key]) {
        $endpoint = new Endpoint('GET', '/gen', match ($generator) {
            'snake' => #[CallConfigs(aliasGenerator: 'snake')] fn (#[Query] int $postId) => $postId,
            'camel' => #[CallConfigs(aliasGenerator: 'camel')] fn (#[Query] int $postId) => $postId,
            'pascal' => #[CallConfigs(aliasGenerator: 'pascal')] fn (#[Query] int $postId) => $postId,
            'kebab' => #[CallConfigs(aliasGenerator: 'kebab')] fn (#[Query] int $postId) => $postId,
        });
        $req = Mockery::mock(WP_REST_Request::class);
        $req->shouldReceive('get_query_params')->andReturn([$key => '10']);

        expect($endpoint->callback($req))
            ->toBeInstanceOf(WP_REST_Response::class)
            ->toHaveProperty('data', 10);
    }
})->group('di', 'options');

test('Coerces built-in scalar types', function () {
    $endpoint = new Endpoint('GET', '/coerce', function (bool $flag, string $name, float $price) {
        return [$flag, $name, $price];
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->shouldReceive('get_url_params')->andReturn([]);
    $req
        ->shouldReceive()
        ->get_query_params()
        ->andReturn(['flag' => 'yes', 'name' => 123, 'price' => '10.5']);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [true, '123', 10.5]);
})->group('di', 'static');

test('Passes through null, mixed and array values without coercion', function () {
    $endpoint = new Endpoint('GET', '/passthrough', function (?int $maybe, mixed $anything, array $list) {
        return [$maybe, $anything, $list];
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->shouldReceive('get_url_params')->andReturn([]);
    $req
        ->shouldReceive()
        ->get_query_params()
        ->andReturn(['maybe' => null, 'anything' => 'raw', 'list' => ['a', 'b']]);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [null, 'raw', ['a', 'b']]);
})->group('di', 'static');

test('Injects non-callable values directly', function () {
    $endpoint = new Endpoint('GET', '/inject-value', function (#[Inject] string $config) {
        return $config;
    });
    $endpoint->getInvoker()->setInjectables(['config' => 'my-value']);
    $req = Mockery::mock(WP_REST_Request::class);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', 'my-value');
})->group('di', 'inject');

// Lazy load parameters

test('LazyLoadParameters resolves parameters on demand through get() and caches them', function () {
    $endpoint = new Endpoint('GET', '/lazy', fn () => null);
    $req = Mockery::mock(WP_REST_Request::class);
    $req->shouldReceive('get_url_params')->once()->andReturn(['id' => '10']);
    $req->shouldReceive('get_query_params')->never();
    $reflection = new ReflectionFunction(fn (int $id) => $id);
    $lazy = new LazyLoadParameters(
        ['request' => $req, 'endpoint' => $endpoint],
        $reflection,
        new Invoker,
    );
    $parameter = $reflection->getParameters()[0];

    expect($lazy->get('id', $parameter))
        ->toBe(10)
        ->and($lazy->get('id', $parameter))
        ->toBe(10)
        ->and($lazy->get(0, $parameter))
        ->toBe(10);
})->group('di', 'lazyload');

test('Injected model parameter is hydrated through strictify call', function () {
    $endpoint = new Endpoint('GET', '/inject-model', function (#[Inject] Post $post) {
        return $post->toDict(useAlias: true, includeNulls: false);
    });
    $endpoint
        ->getInvoker()
        ->setInjectables([
            'post' => fn () => validate([
                'ID' => 10,
                'post_author' => 1,
                'post_title' => 'My title',
                'post_status' => 'publish',
                'post_type' => 'post',
            ], new Post),
        ]);
    $req = Mockery::mock(WP_REST_Request::class);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [
            'ID' => 10,
            'post_author' => 1,
            'post_title' => 'My title',
            'post_status' => 'publish',
            'post_type' => 'post',
        ]);
})->group('di', 'inject');

test('Injected model parameter that is not a model fails hydration', function () {
    $endpoint = new Endpoint('GET', '/inject-not-model', function (#[Inject] Post $post) {
        return $post->toDict(useAlias: true, includeNulls: false);
    });
    $endpoint->getInvoker()->setInjectables(['post' => 'not-a-model']);
    $req = Mockery::mock(WP_REST_Request::class);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('code', 422);
})->group('di', 'inject');

test('Custom Constraint interface attributes are enforced on parameters', function () {
    $endpoint = new Endpoint('GET', '/custom-constraint', function (#[AlwaysFailsConstraint] int $id) {
        return $id;
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->shouldReceive('get_url_params')->andReturn(['id' => 10]);
    $req->shouldReceive('get_query_params')->andReturn([]);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('code', 422)
        ->toHaveProperty('data', [
            'status' => 422,
            'errors' => [
                ['field' => 'id', 'reason' => 'Always fails'],
            ],
        ]);
})->group('di', 'validation');

test('LazyLoadParameters throws NotFoundException for missing values and model properties', function () {
    $endpoint = new Endpoint('GET', '/lazy', fn () => null);
    $req = Mockery::mock(WP_REST_Request::class);
    $req->shouldReceive('get_url_params')->andReturn([]);
    $req->shouldReceive('get_query_params')->andReturn([]);
    $reflection = new ReflectionFunction(fn (int $id) => $id);
    $lazy = new LazyLoadParameters(
        ['request' => $req, 'endpoint' => $endpoint],
        $reflection,
        new Invoker,
    );
    $parameter = $reflection->getParameters()[0];
    $property = new ReflectionProperty(Post::class, 'postTitle');

    expect(fn () => $lazy->get('id', $parameter))
        ->toThrow(NotFoundException::class)
        ->and(fn () => $lazy->get('postTitle', $property))
        ->toThrow(NotFoundException::class);
})->group('di', 'lazyload');

test('DNF intersection arms are skipped during parameter resolution', function () {
    $endpoint = new Endpoint('GET', '/dnf', function ((Countable&ArrayAccess)|int $value) {
        return $value;
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->shouldReceive('get_url_params')->andReturn(['value' => '7']);
    $req->shouldReceive('get_query_params')->andReturn([]);

    expect($endpoint->callback($req))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', 7);
})->group('di', 'lazyload');

// Parameter constraints

test('Parameter constraint attributes are enforced', function (string $value) {
    $endpoint = new Endpoint('GET', '/constrained/(?P<id>[\\d]+)', function (#[Positive] int $id) {
        return $id;
    });
    $req = Mockery::mock(WP_REST_Request::class);
    $req->shouldReceive('get_url_params')->andReturn(['id' => $value]);
    $req->shouldReceive('get_query_params')->andReturn([]);

    $result = $endpoint->callback($req);
    if ($value === '-5') {
        expect($result)
            ->toBeInstanceOf(WpError::class)
            ->toHaveProperty('code', 422)
            ->toHaveProperty('data', [
                'status' => 422,
                'errors' => [
                    ['field' => 'id', 'reason' => 'Must be a positive number'],
                ],
            ]);
    } else {
        expect($result)
            ->toBeInstanceOf(WP_REST_Response::class)
            ->toHaveProperty('data', (int) $value);
    }
})->with(['-5', '10'])->group('di', 'validation');
