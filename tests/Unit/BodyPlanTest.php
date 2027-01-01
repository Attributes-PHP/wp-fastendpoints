<?php

/**
 * Holds tests for the body plan resolution of the Endpoint class.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Tests\Unit\Schemas;

use Attributes\Strictify\Depends;
use Attributes\Strictify\Fields\Alias;
use Attributes\Strictify\Fields\Dict;
use Attributes\Strictify\Fields\Sequence;
use Attributes\Strictify\Fields\Union;
use Attributes\Strictify\Type as StrictifyType;
use Attributes\Wp\FastEndpoints\DI\LazyLoadParameters;
use Attributes\Wp\FastEndpoints\Endpoint;
use Attributes\Wp\FastEndpoints\Helpers\WpError;
use Attributes\Wp\FastEndpoints\Options\Body;
use Attributes\Wp\FastEndpoints\Options\Json;
use Attributes\Wp\FastEndpoints\Options\Query;
use Attributes\Wp\FastEndpoints\Tests\Models\Bulletin;
use Attributes\Wp\FastEndpoints\Tests\Models\Category;
use Attributes\Wp\FastEndpoints\Tests\Models\IntersectionPayload;
use Attributes\Wp\FastEndpoints\Tests\Models\Post;
use Attributes\Wp\FastEndpoints\Tests\Models\PostInterface;
use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use WP_REST_Request;
use WP_REST_Response;

function bodyPlanRequest(array $payload, array $query = [], bool $json = true): WP_REST_Request
{
    $request = Mockery::mock(WP_REST_Request::class);
    $request->allows('get_url_params')->andReturn([]);
    $request->allows('get_query_params')->andReturn($query);
    $request->allows('is_json_content_type')->andReturn($json);

    if ($json) {
        $request->allows('get_json_params')->andReturn($payload);
    } else {
        $request->allows('get_body_params')->andReturn($payload);
    }

    return $request;
}

function bodyPostPayload(): array
{
    return [
        'post_author' => '15',
        'post_title' => 'My title',
        'post_status' => 'publish',
    ];
}

function bodyPostData(): array
{
    return [
        'post_author' => 15,
        'post_title' => 'My title',
        'post_status' => 'publish',
    ];
}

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

test('Embeds each model when a handler declares multiple body parameters', function (bool $json) {
    $endpoint = new Endpoint('POST', '/body', function (Post $post, Category $category): array {
        return [
            'post' => $post->toDict(useAlias: true),
            'category' => $category->toDict(),
        ];
    });
    $request = bodyPlanRequest([
        'post' => bodyPostPayload(),
        'category' => ['name' => 'News'],
    ], json: $json);

    expect($endpoint->callback($request))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('status', 200)
        ->toHaveProperty('data', [
            'post' => bodyPostData(),
            'category' => ['name' => 'News'],
        ]);
})->with([true, false])->group('di', 'body-plan');

test('Does not count query, WordPress, or injected parameters as body parameters', function () {
    $endpoint = new Endpoint('POST', '/body', function (
        Post $post,
        WP_REST_Request $request,
        WP_REST_Response $response,
        Endpoint $currentEndpoint,
        array $filters,
        #[Query]
        int $page,
        #[Depends]
        Category $category,
    ): array {
        return [
            'post' => $post->toDict(useAlias: true),
            'response' => $response::class,
            'endpoint' => $currentEndpoint::class,
            'filters' => $filters,
            'page' => $page,
            'category' => $category::class,
        ];
    });
    $endpoint->setDefinitions(['category' => fn () => new Category]);
    $request = bodyPlanRequest(bodyPostPayload(), ['filters' => ['recent'], 'page' => '2']);

    expect($endpoint->callback($request))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [
            'post' => bodyPostData(),
            'response' => WP_REST_Response::class,
            'endpoint' => Endpoint::class,
            'filters' => ['recent'],
            'page' => 2,
            'category' => Category::class,
        ]);
})->group('di', 'body-plan');

test('Does not treat direct sequence and dictionary parameters as body models', function () {
    $endpoint = new Endpoint('POST', '/body', function (
        Post $post,
        #[Sequence(StrictifyType::int)]
        array $ids,
        #[Dict(key: StrictifyType::string, of: StrictifyType::int)]
        array $scores,
    ): array {
        return [
            'post' => $post->toDict(useAlias: true),
            'ids' => $ids,
            'scores' => $scores,
        ];
    });
    $request = bodyPlanRequest(bodyPostPayload(), [
        'ids' => [1, 2],
        'scores' => ['a' => 3],
    ]);

    expect($endpoint->callback($request))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [
            'post' => bodyPostData(),
            'ids' => [1, 2],
            'scores' => ['a' => 3],
        ]);
})->group('di', 'body-plan');

test('Does not count a whole-payload option as an embedded entry', function () {
    $endpoint = new Endpoint('POST', '/body', function (Post $post, #[Json] array $meta): array {
        return [
            'post' => $post->toDict(useAlias: true),
            'meta' => $meta,
        ];
    });
    $payload = [...bodyPostPayload(), 'meta' => 'value'];
    $request = bodyPlanRequest($payload);

    expect($endpoint->callback($request))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [
            'post' => bodyPostData(),
            'meta' => $payload,
        ]);
})->group('di', 'body-plan');

test('Counts a named body option and resolves embedded models by alias', function () {
    $endpoint = new Endpoint('POST', '/body', function (
        #[Alias('article')]
        Post $post,
        #[Json(name: 'importance')]
        int $importance,
    ): array {
        return [
            'post' => $post->toDict(useAlias: true),
            'importance' => $importance,
        ];
    });
    $request = bodyPlanRequest([
        'article' => bodyPostPayload(),
        'importance' => '3',
    ]);

    expect($endpoint->callback($request))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [
            'post' => bodyPostData(),
            'importance' => 3,
        ]);
})->group('di', 'body-plan');

test('Counts a named form body option', function () {
    $endpoint = new Endpoint('POST', '/body', function (
        Post $post,
        #[Body('importance')]
        int $importance,
    ): array {
        return [
            'post' => $post->toDict(useAlias: true),
            'importance' => $importance,
        ];
    });
    $request = bodyPlanRequest([
        'post' => bodyPostPayload(),
        'importance' => '3',
    ], json: false);

    expect($endpoint->callback($request))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [
            'post' => bodyPostData(),
            'importance' => 3,
        ]);
})->group('di', 'body-plan');

test('Reports a missing required embedded model under its field name', function () {
    $endpoint = new Endpoint('POST', '/body', fn (Post $post, Category $category) => [$post, $category]);
    $request = bodyPlanRequest(['post' => bodyPostPayload()]);

    expect($endpoint->callback($request))
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('data', [
            'status' => 422,
            'errors' => ['category' => ['Must be '.Category::class]],
        ]);
})->group('di', 'body-plan');

test('Uses the default of a missing optional embedded model', function () {
    $endpoint = new Endpoint('POST', '/body', function (Post $post, ?Category $category = null): array {
        return [
            'post' => $post->toDict(useAlias: true),
            'category' => $category?->toDict(),
        ];
    });
    $request = bodyPlanRequest(['post' => bodyPostPayload()]);

    expect($endpoint->callback($request))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [
            'post' => bodyPostData(),
            'category' => null,
        ]);
})->group('di', 'body-plan');

test('Embeds the only model arm of a union', function () {
    $endpoint = new Endpoint('POST', '/body', function (int|Post $post, Category $category): array {
        return [
            'post' => $post instanceof Post ? $post->toDict(useAlias: true) : $post,
            'category' => $category->toDict(),
        ];
    });
    $request = bodyPlanRequest([
        'post' => bodyPostPayload(),
        'category' => ['name' => 'News'],
    ]);

    expect($endpoint->callback($request))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [
            'post' => bodyPostData(),
            'category' => ['name' => 'News'],
        ]);
})->group('di', 'body-plan');

test('Prefers the scalar arm of a union from the query', function () {
    $endpoint = new Endpoint('POST', '/body', function (int|Post $post, Category $category): array {
        return [
            'post' => $post instanceof Post ? $post->toDict(useAlias: true) : $post,
            'category' => $category->toDict(),
        ];
    });
    $request = bodyPlanRequest([
        'post' => bodyPostPayload(),
        'category' => ['name' => 'News'],
    ], ['post' => '15']);

    expect($endpoint->callback($request))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [
            'post' => 15,
            'category' => ['name' => 'News'],
        ]);
})->group('di', 'body-plan');

test('Hydrates each model arm of a union until one accepts the payload', function () {
    $endpoint = new Endpoint('POST', '/body', function (Post|Category $payload): array {
        return [
            'model' => $payload::class,
            'data' => $payload->toDict(),
        ];
    });
    $request = bodyPlanRequest(['name' => 'News']);

    expect($endpoint->callback($request))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [
            'model' => Category::class,
            'data' => ['name' => 'News'],
        ]);
})->group('di', 'body-plan');

test('Uses native order when multiple model arms accept the payload', function () {
    $endpoint = new Endpoint('POST', '/body', function (IntersectionPayload|Category $payload): string {
        return $payload::class;
    });
    $request = bodyPlanRequest(['name' => 'News']);

    expect($endpoint->callback($request))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', IntersectionPayload::class);
})->group('di', 'body-plan');

test('Uses the Union attribute order for model hydration', function () {
    $endpoint = new Endpoint('POST', '/body', function (
        #[Union(Category::class, IntersectionPayload::class)]
        IntersectionPayload|Category $payload,
    ): string {
        return $payload::class;
    });
    $request = bodyPlanRequest(['name' => 'News']);

    expect($endpoint->callback($request))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', Category::class);
})->group('di', 'body-plan');

test('Reports validation when no model arm accepts a union payload', function () {
    $endpoint = new Endpoint('POST', '/body', fn (Post|Category $payload) => $payload);
    $request = bodyPlanRequest(['unexpected' => 'value']);
    $result = $endpoint->callback($request);

    expect($result)
        ->toBeInstanceOf(WpError::class)
        ->and($result->data['status'])
        ->toBe(422)
        ->and($result->data['errors'])
        ->not->toBeEmpty();
})->group('di', 'body-plan');

test('Embeds the direct model arm of a DNF union', function () {
    $endpoint = new Endpoint('POST', '/body', function (
        (IntersectionPayload&PostInterface)|Post|int $post,
        Category $category,
    ): array {
        return [
            'post' => $post instanceof Post ? $post->toDict(useAlias: true) : $post,
            'category' => $category->toDict(),
        ];
    });
    $request = bodyPlanRequest([
        'post' => bodyPostPayload(),
        'category' => ['name' => 'News'],
    ]);

    expect($endpoint->callback($request))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [
            'post' => bodyPostData(),
            'category' => ['name' => 'News'],
        ]);
})->group('di', 'body-plan');

test('Rejects a union without a direct model arm', function () {
    $endpoint = new Endpoint('POST', '/body', fn (\stdClass|\ArrayObject $payload) => $payload);
    $request = bodyPlanRequest(['name' => 'News']);

    expect($endpoint->callback($request))
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('data', [
            'status' => 422,
            'errors' => [
                'payload' => [
                    'Unable to hydrate payload: the type-hint must declare at least one direct BaseModel arm',
                ],
            ],
        ]);
})->group('di', 'body-plan');

test('Rejects a pure intersection instead of hydrating one of its members', function () {
    $endpoint = new Endpoint(
        'POST',
        '/body',
        fn (IntersectionPayload&PostInterface $payload) => $payload,
    );
    $request = bodyPlanRequest(['name' => 'News']);

    expect($endpoint->callback($request))
        ->toBeInstanceOf(WpError::class)
        ->toHaveProperty('data', [
            'status' => 422,
            'errors' => [
                'payload' => [
                    'Unable to hydrate payload: the type-hint must declare at least one direct BaseModel arm',
                ],
            ],
        ]);
})->group('di', 'body-plan');

test('Hydrates nested models, sequences, and dictionaries inside an embedded model', function () {
    $endpoint = new Endpoint('POST', '/body', function (Bulletin $bulletin, Category $category): array {
        return [
            'bulletin' => $bulletin->toDict(),
            'category' => $category->toDict(),
        ];
    });
    $request = bodyPlanRequest([
        'bulletin' => [
            'title' => 'Weekly',
            'ids' => ['1', '2'],
            'scores' => ['a' => '3'],
            'category' => ['name' => 'Nested'],
        ],
        'category' => ['name' => 'News'],
    ]);

    expect($endpoint->callback($request))
        ->toBeInstanceOf(WP_REST_Response::class)
        ->toHaveProperty('data', [
            'bulletin' => [
                'title' => 'Weekly',
                'ids' => [1, 2],
                'scores' => ['a' => 3],
                'category' => ['name' => 'Nested'],
            ],
            'category' => ['name' => 'News'],
        ]);
})->group('di', 'body-plan');
