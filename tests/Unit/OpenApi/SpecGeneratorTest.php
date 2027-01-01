<?php

/**
 * Holds tests for the SpecGenerator class and the Router::openapi() endpoint.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Tests\Unit\OpenApi;

use Attribute;
use Attributes\Strictify\CallConfigs;
use Attributes\Strictify\Depends;
use Attributes\Strictify\Fields\Alias;
use Attributes\Strictify\Fields\Constraints\Digit;
use Attributes\Strictify\Fields\Constraints\Email;
use Attributes\Wp\FastEndpoints\OpenApi\OpenApi;
use Attributes\Wp\FastEndpoints\OpenApi\SpecGenerator;
use Attributes\Wp\FastEndpoints\Options\BaseOption;
use Attributes\Wp\FastEndpoints\Options\Cookie;
use Attributes\Wp\FastEndpoints\Options\File;
use Attributes\Wp\FastEndpoints\Options\Header;
use Attributes\Wp\FastEndpoints\Options\Json;
use Attributes\Wp\FastEndpoints\Options\Query;
use Attributes\Wp\FastEndpoints\Options\Url;
use Attributes\Wp\FastEndpoints\Router;
use Attributes\Wp\FastEndpoints\Tests\Helpers\Helpers;
use Attributes\Wp\FastEndpoints\Tests\Models\Post;
use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use WP_REST_Request;

use function defined;
use function json_encode;

beforeEach(function () {
    Depends::cacheScope(per: 'run');
    Depends::cacheClear();
    Monkey\setUp();
    Functions\when('register_rest_route')->justReturn(true);
});

afterEach(function () {
    Monkey\tearDown();
});

#[Attribute(Attribute::TARGET_PARAMETER)]
class ExtraQueryOption extends BaseOption
{
    public function resolve(WP_REST_Request $request, int $extra = 0): mixed
    {
        return $request->get_query_params()[$this->fieldName] ?? $extra;
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
class DependsQueryOption extends BaseOption
{
    public function resolve(WP_REST_Request $request, #[Depends] string $dep = 'none'): mixed
    {
        return $dep;
    }
}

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
        ->toBe('3.1.0')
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
                ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string', 'default' => '']],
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
            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 1]],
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
            ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string', 'default' => '']],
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

test('The served spec passes through the fastendpoints_openapi_spec filter', function () {
    $router = new Router('my-api', 'v1');
    $router->get('ping', fn (): array => ['pong' => true]);
    $specEndpoint = $router->openapi('openapi.json', title: 'Test API', version: '2.0.0');
    $router->registerEndpoints();

    $receivedRouter = null;
    Filters\expectApplied('fastendpoints_openapi_spec')
        ->once()
        ->andReturnUsing(function (array $spec, Router $filteredRouter) use (&$receivedRouter): array {
            $receivedRouter = $filteredRouter;
            $spec['info']['contact'] = ['name' => 'Support'];
            $spec['paths']['/my-api/v1/ping']['get']['summary'] = 'Overridden summary';

            return $spec;
        });

    $spec = Helpers::getNonPublicClassProperty($specEndpoint, 'handler')();

    expect($receivedRouter)
        ->toBe($router)
        ->and($spec['info'])
        ->toBe(['title' => 'Test API', 'version' => '2.0.0', 'contact' => ['name' => 'Support']])
        ->and($spec['paths']['/my-api/v1/ping']['get']['summary'])
        ->toBe('Overridden summary');
})->group('openapi', 'spec');

test('OpenApi attribute adds operationId, error responses and extra keys', function () {
    $router = new Router('my-api', 'v1');
    $router->get('posts/(?P<ID>[\d]+)', #[OpenApi(
        operationId: 'getPost',
        responses: [422 => ['description' => 'Validation failed']],
        extra: ['x-audience' => 'public'],
    )]
    function (int $ID): array {
        return [];
    })->returns(Post::class);
    $router->registerEndpoints();

    $operation = (new SpecGenerator('Test API', '1.0.0'))->generate($router)['paths']['/my-api/v1/posts/{ID}']['get'];

    expect($operation['operationId'])
        ->toBe('getPost')
        ->and($operation['responses']['422'])
        ->toBe(['description' => 'Validation failed'])
        ->and($operation['responses']['200']['content']['application/json']['schema'])
        ->toBe(['$ref' => '#/components/schemas/Post'])
        ->and($operation['x-audience'])
        ->toBe('public');
})->group('openapi', 'spec');

test('OpenApi attribute responses and extra override the derived operation', function () {
    $router = new Router('my-api', 'v1');
    $router->get('ping', #[OpenApi(
        responses: ['200' => ['description' => 'Custom success']],
        extra: ['parameters' => [['name' => 'token', 'in' => 'header', 'schema' => ['type' => 'string']]]],
    )]
    function (#[Query] string $search = ''): array {
        return [];
    });
    $router->registerEndpoints();

    $operation = (new SpecGenerator('Test API', '1.0.0'))->generate($router)['paths']['/my-api/v1/ping']['get'];

    expect($operation['responses'])
        ->toBe(['200' => ['description' => 'Custom success']])
        ->and($operation['parameters'])
        ->toBe([['name' => 'token', 'in' => 'header', 'schema' => ['type' => 'string']]]);
})->group('openapi', 'spec');

test('Depends parameters document the request inputs of their definition factories', function () {
    $router = new Router('my-api', 'v1');
    $router->inject('post', fn (int $ID, string $scope = 'read'): string => "$ID:$scope");
    $router->get('posts/(?P<ID>[\d]+)', fn (#[Depends] string $post): array => []);
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);

    expect($spec['paths']['/my-api/v1/posts/{ID}']['get']['parameters'])
        ->toBe([
            ['name' => 'ID', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
            ['name' => 'scope', 'in' => 'query', 'schema' => ['type' => 'string', 'default' => 'read']],
        ]);
})->group('openapi', 'spec');

test('Depends factories with model type-hints become the request body', function () {
    $router = new Router('my-api', 'v1');
    $router->inject('post', fn (Post $post): Post => $post);
    $router->post('posts', fn (#[Depends] Post $post): array => []);
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);

    expect($spec['paths']['/my-api/v1/posts']['post']['requestBody'])
        ->toBe([
            'content' => [
                'application/json' => ['schema' => ['$ref' => '#/components/schemas/Post']],
            ],
            'required' => true,
        ]);
})->group('openapi', 'spec');

test('Nested Depends parameters resolve further definitions', function () {
    $router = new Router('my-api', 'v1');
    $router->inject('name', fn (string $firstName): string => $firstName);
    $router->inject('user', fn (#[Depends] string $name, int $age): string => "$name:$age");
    $router->get('user', fn (#[Depends] string $user): array => []);
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);

    expect($spec['paths']['/my-api/v1/user']['get']['parameters'])
        ->toBe([
            ['name' => 'firstName', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string']],
            ['name' => 'age', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer']],
        ]);
})->group('openapi', 'spec');

test('A cycle of Depends definitions stops the expansion', function () {
    $router = new Router('my-api', 'v1');
    $router->inject('user', fn (#[Depends] string $user): string => $user);
    $router->get('user', fn (#[Depends] string $user): array => []);
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);

    expect($spec['paths']['/my-api/v1/user']['get'])->not->toHaveKey('parameters');
})->group('openapi', 'spec');

test('Option attributes document the request inputs of their resolve() signature', function () {
    $router = new Router('my-api', 'v1');
    $router->get('options', fn (#[ExtraQueryOption] string $value): array => []);
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);

    expect($spec['paths']['/my-api/v1/options']['get']['parameters'])
        ->toBe([
            ['name' => 'value', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string']],
            ['name' => 'extra', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 0]],
        ]);
})->group('openapi', 'spec');

test('Nested Depends inside an option resolve() signature resolve further definitions', function () {
    $router = new Router('my-api', 'v1');
    $router->inject('dep', fn (int $level): string => (string) $level);
    $router->get('options', fn (#[DependsQueryOption] string $value): array => []);
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);

    expect($spec['paths']['/my-api/v1/options']['get']['parameters'])
        ->toBe([
            ['name' => 'value', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string']],
            ['name' => 'level', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer']],
        ]);
})->group('openapi', 'spec');

test('CallConfigs alias generator renames handler parameters', function () {
    $router = new Router('my-api', 'v1');
    $router->get('options', #[CallConfigs(aliasGenerator: 'snake')]
    function (#[Query] int $postId, string $searchTerm = ''): array {
        return [];
    });
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);

    expect($spec['paths']['/my-api/v1/options']['get']['parameters'])
        ->toBe([
            ['name' => 'post_id', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer']],
            ['name' => 'search_term', 'in' => 'query', 'schema' => ['type' => 'string', 'default' => '']],
        ]);
})->group('openapi', 'spec');

test('Alias attribute renames handler parameters', function () {
    $router = new Router('my-api', 'v1');
    $router->get('hello', function (#[Alias('hello')] string $greeting, #[Query, Alias('post_id')] int $postId): array {
        return [];
    });
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);

    expect($spec['paths']['/my-api/v1/hello']['get']['parameters'])
        ->toBe([
            ['name' => 'hello', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string']],
            ['name' => 'post_id', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer']],
        ]);
})->group('openapi', 'spec');

test('constraints on handler parameters map into the parameter schema', function () {
    $router = new Router('my-api', 'v1');
    $router->get('constraints', function (#[Query, Digit] string $code, #[Query, Email] string $email): array {
        return [];
    });
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);

    expect($spec['paths']['/my-api/v1/constraints']['get']['parameters'])
        ->toBe([
            [
                'name' => 'code',
                'in' => 'query',
                'required' => true,
                'schema' => ['type' => 'string', 'pattern' => '^[0-9]+$'],
            ],
            [
                'name' => 'email',
                'in' => 'query',
                'required' => true,
                'schema' => ['type' => 'string', 'format' => 'email'],
            ],
        ]);
})->group('openapi', 'spec');

test('hasCap documents cookie nonce and Application Password authentication', function () {
    $router = new Router('my-api', 'v1');
    $router->get('public', fn (): array => []);
    $router->get('private', fn (): array => [])->hasCap('edit_posts');
    $router
        ->post('write', fn (): array => [])
        ->hasCap('edit_post', '<ID>')
        ->hasCap('publish_posts');
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);

    expect($spec['paths']['/my-api/v1/public']['get'])
        ->not
        ->toHaveKey('security')
        ->and($spec['paths']['/my-api/v1/private']['get']['security'])
        ->toBe([
            ['cookieAuth' => [], 'nonceAuth' => []],
            ['basicAuth' => []],
        ])
        ->and($spec['paths']['/my-api/v1/private']['get']['x-capabilities'])
        ->toBe(['edit_posts'])
        ->and($spec['paths']['/my-api/v1/write']['post']['x-capabilities'])
        ->toBe(['edit_post', 'publish_posts'])
        ->and($spec['components']['securitySchemes'])
        ->toBe([
            'basicAuth' => [
                'type' => 'http',
                'scheme' => 'basic',
                'description' => 'Authenticate with a WordPress username and an Application Password.',
            ],
            'cookieAuth' => [
                'type' => 'apiKey',
                'in' => 'cookie',
                'name' => defined('LOGGED_IN_COOKIE') ? LOGGED_IN_COOKIE : 'wordpress_logged_in_{COOKIEHASH}',
                'description' => 'WordPress logged-in cookie. Must be used together with nonceAuth.',
            ],
            'nonceAuth' => [
                'type' => 'apiKey',
                'in' => 'header',
                'name' => 'X-WP-Nonce',
                'description' => 'WordPress REST nonce for the wp_rest action. Must be used together with cookieAuth.',
            ],
        ]);
})->group('openapi', 'spec');

test('Specifications without security or models declare no components', function () {
    $router = new Router('my-api', 'v1');
    $router->get('public', fn (): array => []);
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);

    expect($spec)
        ->not->toHaveKey('components')->and($spec['paths']['/my-api/v1/public']['get'])
        ->not->toHaveKey('security');
})->group('openapi', 'spec');

test('Secured specifications without models declare only the security schemes', function () {
    $router = new Router('my-api', 'v1');
    $router->get('private', fn (): array => [])->hasCap('edit_posts');
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);

    expect($spec['components'])
        ->toHaveKey('securitySchemes')
        ->and($spec['components'])
        ->not->toHaveKey('schemas');
})->group('openapi', 'spec');

test('A router without endpoints serves an empty paths object', function () {
    $router = new Router('my-api', 'v1');
    $specEndpoint = $router->openapi('openapi.json', title: 'Test API', version: '2.0.0');
    $router->registerEndpoints();

    $spec = Helpers::getNonPublicClassProperty($specEndpoint, 'handler')();

    // OpenAPI requires paths to be a map, so it must encode as an object, not []
    expect(json_encode($spec['paths']))->toBe('{}');
})->group('openapi', 'spec');

test('openapi(docs:) declares the document-level fields', function () {
    $router = new Router('my-api', 'v1');
    $router->get('ping', fn (): array => ['pong' => true]);
    $specEndpoint = $router->openapi(
        'openapi.json',
        title: 'Test API',
        version: '2.0.0',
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
    $router->registerEndpoints();

    $spec = Helpers::getNonPublicClassProperty($specEndpoint, 'handler')();

    expect($spec['info'])
        ->toBe([
            'title' => 'Test API',
            'version' => '2.0.0',
            'contact' => ['name' => 'Support'],
            'license' => ['name' => 'MIT'],
        ])
        ->and($spec['servers'])
        ->toBe([['url' => 'https://example.com/wp-json']])
        ->and($spec['tags'])
        ->toBe([['name' => 'posts', 'description' => 'Post operations']])
        ->and($spec['externalDocs'])
        ->toBe(['url' => 'https://example.com/docs'])
        ->and($spec['security'])
        ->toBe([['basicAuth' => []]])
        ->and($spec['jsonSchemaDialect'])
        ->toBe('https://spec.openapis.org/oas/3.1/dialect/base')
        ->and($spec['webhooks'])
        ->toBe(['newPost' => ['post' => ['responses' => ['200' => ['description' => 'OK']]]]]);
})->group('openapi', 'spec');

test('Document info merges over the derived title and version', function () {
    $router = new Router('my-api', 'v1');
    $router->get('ping', fn (): array => ['pong' => true]);
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate(
        $router,
        docs: new OpenApi(info: ['title' => 'Custom API', 'termsOfService' => 'https://example.com/terms']),
    );

    expect($spec['info'])->toBe([
        'title' => 'Custom API',
        'version' => '1.0.0',
        'termsOfService' => 'https://example.com/terms',
    ]);
})->group('openapi', 'spec');

test('Handler attributes declare operation servers, security and externalDocs', function () {
    $router = new Router('my-api', 'v1');
    $router->get('private', #[OpenApi(
        servers: [['url' => 'https://example.com']],
        security: [['basicAuth' => []]],
        externalDocs: ['url' => 'https://example.com/docs'],
    )]
    function (): array {
        return [];
    })->hasCap('edit_posts');
    $router->registerEndpoints();

    $spec = (new SpecGenerator('Test API', '1.0.0'))->generate($router);
    $operation = $spec['paths']['/my-api/v1/private']['get'];

    expect($operation['servers'])
        ->toBe([['url' => 'https://example.com']])
        ->and($operation['security'])
        ->toBe([['basicAuth' => []]])
        ->and($operation['externalDocs'])
        ->toBe(['url' => 'https://example.com/docs'])
        // Declared security still marks the document as secured
        ->and($spec['components'])
        ->toHaveKey('securitySchemes');
})->group('openapi', 'spec');
