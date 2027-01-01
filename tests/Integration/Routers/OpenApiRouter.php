<?php

/**
 * Holds a FastEndpoints router that exercises every type-hint the OpenAPI
 * specification generator derives from handler signatures and models.
 *
 * @license MIT
 */

declare(strict_types=1);

use Attributes\Strictify\Fields\Constraints\Between;
use Attributes\Strictify\Fields\Constraints\In;
use Attributes\Strictify\Fields\Constraints\Max;
use Attributes\Strictify\Fields\Constraints\Min;
use Attributes\Strictify\Fields\Constraints\MultipleOf;
use Attributes\Strictify\Fields\Constraints\Negative;
use Attributes\Strictify\Fields\Constraints\Positive;
use Attributes\Strictify\Fields\Constraints\Regex;
use Attributes\Wp\FastEndpoints\OpenApi\OpenApi;
use Attributes\Wp\FastEndpoints\Options\Any;
use Attributes\Wp\FastEndpoints\Options\Body;
use Attributes\Wp\FastEndpoints\Options\Cookie;
use Attributes\Wp\FastEndpoints\Options\File;
use Attributes\Wp\FastEndpoints\Options\Header;
use Attributes\Wp\FastEndpoints\Options\Json;
use Attributes\Wp\FastEndpoints\Options\Query;
use Attributes\Wp\FastEndpoints\Options\Url;
use Attributes\Wp\FastEndpoints\Router;
use Attributes\Wp\FastEndpoints\Tests\Models\Post;
use Attributes\Wp\FastEndpoints\Tests\Models\Status;
use Attributes\Wp\FastEndpoints\Tests\Models\StrictPayload;
use Attributes\Wp\FastEndpoints\Tests\Models\Toggle;
use Attributes\Wp\FastEndpoints\Tests\Models\TypeHintsPayload;

$router = new Router('openapi', 'v1');

// Scalar type-hints as query parameters
$router->get('scalars', function (
    #[Query]
    int $anInt,
    #[Query]
    float $aFloat,
    #[Query]
    string $aString,
    #[Query]
    bool $aBool,
    #[Query]
    array $anArray,
): array {
    return [];
});

// Union type-hints
$router->get('unions', function (
    #[Query]
    int|float $intOrFloat,
    #[Query]
    int|string $intOrString,
): array {
    return [];
});

// Nullable type-hints
$router->get('nullables', function (
    #[Query]
    ?string $aNullableString = null,
    #[Query]
    ?int $aNullableInt = null,
): array {
    return [];
});

// Enum type-hints (backed and pure)
$router->get('enums', function (
    #[Query]
    Status $status,
    #[Query]
    Toggle $toggle,
): array {
    return [];
});

// DateTimeInterface type-hint
$router->get('datetime', function (
    #[Query]
    DateTimeImmutable $date,
): array {
    return [];
});

// Model type-hint becomes the request body
$router
    ->post('model-body', function (Post $post): array {
        return [];
    })
    ->returns(Post::class);

// Model with every field attribute as request body and response
$router
    ->post('type-hints-payload', function (TypeHintsPayload $payload): array {
        return [];
    })
    ->returns(TypeHintsPayload::class);

// Model with extra=forbid config
$router
    ->post('strict-payload', function (StrictPayload $payload): array {
        return [];
    })
    ->returns(StrictPayload::class);

// Option attributes map to their OpenAPI locations
$router->get('options/(?P<ID>[\d]+)', function (
    #[Url]
    int $ID,
    #[Query('search')]
    string $search = '',
    #[Header('x-token')]
    string $token = '',
    #[Cookie]
    string $session = '',
): array {
    return [];
});

// Json and Body options become the request body
$router->post('body-options', function (
    #[Json('title')]
    string $title,
    #[Body('count')]
    int $count,
): array {
    return [];
});

// File option becomes a multipart request body
$router->post('upload', function (#[File] array $myFile): array {
    return [];
});

// Any option is documented as a query parameter
$router->post('any', function (#[Any] int $value): array {
    return [];
});

// Constraints applied directly on handler parameters
$router->get('constraints', function (
    #[Query, Positive]
    int $positive,
    #[Query, Negative]
    int $negative,
    #[Query, Min(5)]
    int $min,
    #[Query, Max(100)]
    int $max,
    #[Query, Between(1, 10)]
    int $between,
    #[Query, MultipleOf(5)]
    int $multipleOf,
    #[Query, Regex('/^[a-z]+$/')]
    string $regex,
    #[Query, In('a', 'b')]
    string $in,
): array {
    return [];
});

// OpenApi attribute documents the operation
$router->get('documented', #[OpenApi(
    summary: 'A documented endpoint',
    description: 'Longer description of the endpoint',
    tags: ['docs'],
    deprecated: true,
    operationId: 'getDocumented',
    responses: [422 => ['description' => 'Validation failed']],
    extra: ['x-audience' => 'public'],
)]
function (): array {
    return [];
});

// Route regex patterns become path templates with the pattern kept
$router->get('posts/(?P<postId>[\d]+)/comments/(?P<commentId>\w+)', function (
    int $postId,
    string $commentId,
): array {
    return [];
});

// Sub-router endpoints are included in the specification
$subRouter = new Router('sub');
$subRouter->get('ping', function (#[Query] string $message = ''): array {
    return [];
});
$router->includeRouter($subRouter);

// Capabilities mark the operation as authenticated
$router
    ->get('private', function (): array {
        return [];
    })
    ->hasCap('edit_posts');

// The specification endpoint itself
$router->openapi(
    'openapi.json',
    title: 'Test API',
    version: '1.2.3',
    docs: new OpenApi(
        info: ['contact' => ['name' => 'Support'], 'license' => ['name' => 'MIT']],
        servers: [['url' => 'https://example.com/wp-json']],
        tags: [['name' => 'posts', 'description' => 'Post operations']],
        externalDocs: ['url' => 'https://example.com/docs'],
        security: [['basicAuth' => []]],
        jsonSchemaDialect: 'https://spec.openapis.org/oas/3.1/dialect/base',
        webhooks: ['newPost' => ['post' => ['responses' => ['200' => ['description' => 'OK']]]]],
    ),
);

return $router;
