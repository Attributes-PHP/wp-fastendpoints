<?php

/**
 * Holds integration tests for the OpenAPI specification served by
 * Router::openapi(), covering every type-hint the generator derives from
 * handler signatures and strictify models.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Tests\Integration;

use Attributes\Wp\FastEndpoints\Router;
use Attributes\Wp\FastEndpoints\Tests\Helpers\Helpers;
use WP_REST_Request;
use WP_REST_Server;

use function add_filter;
use function defined;
use function remove_filter;

/*
 * We need to provide the base test class to every integration test.
 * This will enable us to use all the WordPress test goodies, such as
 * factories and proper test cleanup.
 */
uses(TestCase::class);

beforeEach(function () {
    parent::setUp();

    // Set up a REST server instance.
    global $wp_rest_server;

    $this->server = $wp_rest_server = new WP_REST_Server;
    $router = Helpers::getRouter('OpenApiRouter.php');
    $router->register();
    do_action('rest_api_init', $this->server);

    $response = $this->server->dispatch(
        new WP_REST_Request('GET', '/openapi/v1/openapi.json'),
    );
    expect($response->get_status())->toBe(200);
    $this->spec = $response->get_data();
});

afterEach(function () {
    global $wp_rest_server;
    $wp_rest_server = null;

    parent::tearDown();
});

test('Spec meta and info', function () {
    expect($this->spec)
        ->toBeArray()
        ->and($this->spec['openapi'])
        ->toBe('3.1.0')
        ->and($this->spec['info'])
        ->toBe([
            'title' => 'Test API',
            'version' => '1.2.3',
            'contact' => ['name' => 'Support'],
            'license' => ['name' => 'MIT'],
        ])
        ->and($this->spec['paths'])
        ->toBeArray()
        ->and($this->spec['components']['schemas'])
        ->toBeArray();
})->group('openapi');

test('openapi(docs:) declares the document-level fields', function () {
    expect($this->spec['servers'])
        ->toBe([['url' => 'https://example.com/wp-json']])
        ->and($this->spec['tags'])
        ->toBe([['name' => 'posts', 'description' => 'Post operations']])
        ->and($this->spec['externalDocs'])
        ->toBe(['url' => 'https://example.com/docs'])
        ->and($this->spec['security'])
        ->toBe([['basicAuth' => []]])
        ->and($this->spec['jsonSchemaDialect'])
        ->toBe('https://spec.openapis.org/oas/3.1/dialect/base')
        ->and($this->spec['webhooks'])
        ->toBe(['newPost' => ['post' => ['responses' => ['200' => ['description' => 'OK']]]]]);
})->group('openapi');

test('Spec endpoint excludes itself', function () {
    expect($this->spec['paths'])->not->toHaveKey('/openapi/v1/openapi.json');
})->group('openapi');

test('Spec endpoint is hidden from the REST API index', function () {
    $index = $this->server->dispatch(new WP_REST_Request('GET', '/'))->get_data();

    expect($index['routes'])
        ->toHaveKey('/openapi/v1/scalars')
        ->and($index['routes'])
        ->not->toHaveKey('/openapi/v1/openapi.json');
})->group('openapi');

test('The fastendpoints_openapi_spec filter complements and overrides the served spec', function () {
    $receivedRouter = null;
    $callback = function (array $spec, $router) use (&$receivedRouter): array {
        $receivedRouter = $router;
        $spec['info']['termsOfService'] = 'https://example.com/terms';
        $spec['paths']['/openapi/v1/scalars']['get']['summary'] = 'Overridden summary';

        return $spec;
    };
    add_filter('fastendpoints_openapi_spec', $callback, 10, 2);

    $spec = $this->server->dispatch(new WP_REST_Request('GET', '/openapi/v1/openapi.json'))->get_data();

    remove_filter('fastendpoints_openapi_spec', $callback);

    expect($receivedRouter)
        ->toBeInstanceOf(Router::class)
        ->and($spec['info']['termsOfService'])
        ->toBe('https://example.com/terms')
        // The filter receives the spec after the openapi(docs:) fields were applied
        ->and($spec['info']['license'])
        ->toBe(['name' => 'MIT'])
        ->and($spec['paths']['/openapi/v1/scalars']['get']['summary'])
        ->toBe('Overridden summary')
        ->and($spec['paths']['/openapi/v1/scalars']['get']['parameters'][0])
        ->toBe(['name' => 'anInt', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer']]);
})->group('openapi');

test('Scalar type-hints: int, float, string, bool, array', function () {
    expect($this->spec['paths']['/openapi/v1/scalars']['get']['parameters'])
        ->toBe([
            ['name' => 'anInt', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer']],
            ['name' => 'aFloat', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'number']],
            ['name' => 'aString', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string']],
            ['name' => 'aBool', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'boolean']],
            ['name' => 'anArray', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'array']],
        ]);
})->group('openapi');

test('Union type-hints become oneOf', function () {
    expect($this->spec['paths']['/openapi/v1/unions']['get']['parameters'])
        ->toBe([
            [
                'name' => 'intOrFloat',
                'in' => 'query',
                'required' => true,
                'schema' => ['oneOf' => [['type' => 'integer'], ['type' => 'number']]],
            ],
            [
                'name' => 'intOrString',
                'in' => 'query',
                'required' => true,
                'schema' => ['oneOf' => [['type' => 'string'], ['type' => 'integer']]],
            ],
        ]);
})->group('openapi');

test('Nullable type-hints become type arrays', function () {
    expect($this->spec['paths']['/openapi/v1/nullables']['get']['parameters'])
        ->toBe([
            [
                'name' => 'aNullableString',
                'in' => 'query',
                'schema' => ['type' => ['string', 'null']],
            ],
            [
                'name' => 'aNullableInt',
                'in' => 'query',
                'schema' => ['type' => ['integer', 'null']],
            ],
        ]);
})->group('openapi');

test('Backed and pure enum type-hints', function () {
    expect($this->spec['paths']['/openapi/v1/enums']['get']['parameters'])
        ->toBe([
            [
                'name' => 'status',
                'in' => 'query',
                'required' => true,
                'schema' => ['type' => 'string', 'enum' => ['publish', 'draft', 'private']],
            ],
            [
                'name' => 'toggle',
                'in' => 'query',
                'required' => true,
                'schema' => ['type' => 'string', 'enum' => ['Enabled', 'Disabled']],
            ],
        ]);
})->group('openapi');

test('DateTimeInterface type-hint becomes a date-time string', function () {
    expect($this->spec['paths']['/openapi/v1/datetime']['get']['parameters'])
        ->toBe([
            [
                'name' => 'date',
                'in' => 'query',
                'required' => true,
                'schema' => ['type' => 'string', 'format' => 'date-time'],
            ],
        ]);
})->group('openapi');

test('Model type-hint becomes the request body and returns() the response', function () {
    $operation = $this->spec['paths']['/openapi/v1/model-body']['post'];

    expect($operation['requestBody'])
        ->toBe([
            'content' => [
                'application/json' => ['schema' => ['$ref' => '#/components/schemas/Post']],
            ],
            'required' => true,
        ])
        ->and($operation['responses']['200']['content']['application/json']['schema'])
        ->toBe(['$ref' => '#/components/schemas/Post']);
})->group('openapi');

test('Option attributes map to their OpenAPI locations', function () {
    expect($this->spec['paths']['/openapi/v1/options/{ID}']['get']['parameters'])
        ->toBe([
            ['name' => 'ID', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
            ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string', 'default' => '']],
            ['name' => 'x-token', 'in' => 'header', 'schema' => ['type' => 'string', 'default' => '']],
            ['name' => 'session', 'in' => 'cookie', 'schema' => ['type' => 'string', 'default' => '']],
        ]);
})->group('openapi');

test('Json and Body options become a named request body', function () {
    expect($this->spec['paths']['/openapi/v1/body-options']['post']['requestBody'])
        ->toBe([
            'content' => [
                'application/json' => [
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'count' => ['type' => 'integer'],
                        ],
                        'required' => ['title', 'count'],
                    ],
                ],
            ],
            'required' => true,
        ]);
})->group('openapi');

test('File option becomes a multipart request body', function () {
    expect($this->spec['paths']['/openapi/v1/upload']['post']['requestBody'])
        ->toBe([
            'content' => [
                'multipart/form-data' => [
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'myFile' => ['type' => 'string', 'format' => 'binary'],
                        ],
                        'required' => ['myFile'],
                    ],
                ],
            ],
            'required' => true,
        ]);
})->group('openapi');

test('Any option is documented as a query parameter', function () {
    expect($this->spec['paths']['/openapi/v1/any']['post']['parameters'])
        ->toBe([
            ['name' => 'value', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer']],
        ]);
})->group('openapi');

test('Constraints on handler parameters', function () {
    expect($this->spec['paths']['/openapi/v1/constraints']['get']['parameters'])
        ->toBe([
            [
                'name' => 'positive',
                'in' => 'query',
                'required' => true,
                'schema' => ['type' => 'integer', 'exclusiveMinimum' => 0],
            ],
            [
                'name' => 'negative',
                'in' => 'query',
                'required' => true,
                'schema' => ['type' => 'integer', 'exclusiveMaximum' => 0],
            ],
            [
                'name' => 'min',
                'in' => 'query',
                'required' => true,
                'schema' => ['type' => 'integer', 'minimum' => 5],
            ],
            [
                'name' => 'max',
                'in' => 'query',
                'required' => true,
                'schema' => ['type' => 'integer', 'maximum' => 100],
            ],
            [
                'name' => 'between',
                'in' => 'query',
                'required' => true,
                'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
            ],
            [
                'name' => 'multipleOf',
                'in' => 'query',
                'required' => true,
                'schema' => ['type' => 'integer', 'multipleOf' => 5],
            ],
            [
                'name' => 'regex',
                'in' => 'query',
                'required' => true,
                'schema' => ['type' => 'string', 'pattern' => '^[a-z]+$'],
            ],
            [
                'name' => 'in',
                'in' => 'query',
                'required' => true,
                'schema' => ['type' => 'string', 'enum' => ['a', 'b']],
            ],
        ]);
})->group('openapi');

test('OpenApi attribute documents summary, description, tags and deprecated', function () {
    $operation = $this->spec['paths']['/openapi/v1/documented']['get'];

    expect($operation['summary'])
        ->toBe('A documented endpoint')
        ->and($operation['description'])
        ->toBe('Longer description of the endpoint')
        ->and($operation['tags'])
        ->toBe(['docs'])
        ->and($operation['deprecated'])
        ->toBeTrue();
})->group('openapi');

test('OpenApi attribute adds operationId, error responses and extra keys', function () {
    $operation = $this->spec['paths']['/openapi/v1/documented']['get'];

    expect($operation['operationId'])
        ->toBe('getDocumented')
        ->and($operation['responses']['422'])
        ->toBe(['description' => 'Invalid data'])
        ->and($operation['responses']['200'])
        ->toBe(['description' => 'Successful response'])
        ->and($operation['x-audience'])
        ->toBe('public');
})->group('openapi');

test('Route regex patterns become path templates', function () {
    expect($this->spec['paths'])
        ->toHaveKey('/openapi/v1/posts/{postId}/comments/{commentId}')
        ->and($this->spec['paths']['/openapi/v1/posts/{postId}/comments/{commentId}']['get']['parameters'])
        ->toBe([
            ['name' => 'postId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
            [
                'name' => 'commentId',
                'in' => 'path',
                'required' => true,
                'schema' => ['type' => 'string', 'pattern' => '\w+'],
            ],
        ]);
})->group('openapi');

test('Sub-router endpoints are included in the specification', function () {
    expect($this->spec['paths'])
        ->toHaveKey('/openapi/v1/sub/ping')
        ->and($this->spec['paths']['/openapi/v1/sub/ping']['get']['parameters'])
        ->toBe([
            ['name' => 'message', 'in' => 'query', 'schema' => ['type' => 'string', 'default' => '']],
        ]);
})->group('openapi');

test('hasCap documents cookie nonce and Application Password authentication', function () {
    expect($this->spec['paths']['/openapi/v1/private']['get']['security'])
        ->toBe([
            ['cookieAuth' => [], 'nonceAuth' => []],
            ['basicAuth' => []],
        ])
        ->and($this->spec['paths']['/openapi/v1/private']['get']['x-capabilities'])
        ->toBe(['edit_posts'])
        ->and($this->spec['components']['securitySchemes'])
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
})->group('openapi');

test('Model schema: scalar type-hints', function () {
    $schema = $this->spec['components']['schemas']['TypeHintsPayload'];

    expect($schema['properties']['anInt'])
        ->toBe(['type' => 'integer'])
        ->and($schema['properties']['aFloat'])
        ->toBe(['type' => 'number'])
        ->and($schema['properties']['aString'])
        ->toBe(['type' => 'string'])
        ->and($schema['properties']['aBool'])
        ->toBe(['type' => 'boolean'])
        ->and($schema['properties']['anArray'])
        ->toBe(['type' => 'array']);
})->group('openapi');

test('Model schema: union and nullable type-hints', function () {
    $schema = $this->spec['components']['schemas']['TypeHintsPayload'];

    expect($schema['properties']['aUnion'])
        ->toBe(['oneOf' => [['type' => 'integer'], ['type' => 'number']]])
        ->and($schema['properties']['aNullableUnion'])
        ->toBe(['oneOf' => [['type' => 'string'], ['type' => 'integer'], ['type' => 'null']]])
        ->and($schema['properties']['aNullable'])
        ->toBe(['type' => ['string', 'null']]);
})->group('openapi');

test('Model schema: enum type-hints', function () {
    $schema = $this->spec['components']['schemas']['TypeHintsPayload'];

    expect($schema['properties']['aBackedEnum'])
        ->toBe(['type' => 'string', 'enum' => ['publish', 'draft', 'private']])
        ->and($schema['properties']['aPureEnum'])
        ->toBe(['type' => 'string', 'enum' => ['Enabled', 'Disabled']]);
})->group('openapi');

test('Model schema: DateTimeInterface type-hint', function () {
    $schema = $this->spec['components']['schemas']['TypeHintsPayload'];

    expect($schema['properties']['aDateTime'])
        ->toBe(['type' => 'string', 'format' => 'date-time']);
})->group('openapi');

test('Model schema: Sequence and Dict field attributes', function () {
    $schema = $this->spec['components']['schemas']['TypeHintsPayload'];

    expect($schema['properties']['aSequence'])
        ->toBe(['type' => 'array', 'items' => ['type' => 'integer']])
        ->and($schema['properties']['aUniqueSequence'])
        ->toBe(['type' => 'array', 'items' => ['type' => 'string'], 'uniqueItems' => true])
        ->and($schema['properties']['aSequenceOfUnion'])
        ->toBe(['type' => 'array', 'items' => ['oneOf' => [['type' => 'integer'], ['type' => 'string']]]])
        ->and($schema['properties']['aDict'])
        ->toBe(['type' => 'object', 'additionalProperties' => ['type' => 'integer']])
        ->and($schema['properties']['aDictOfSequence'])
        ->toBe(['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'integer']]]);
})->group('openapi');

test('Model schema: Union and Intersection field attributes', function () {
    $schema = $this->spec['components']['schemas']['TypeHintsPayload'];

    expect($schema['properties']['aUnionAttribute'])
        ->toBe(['oneOf' => [['type' => 'integer'], ['type' => 'string']]])
        ->and($schema['properties']['anIntersectionAttribute'])
        ->toBe([
            'allOf' => [['$ref' => '#/components/schemas/Category'], ['$ref' => '#/components/schemas/TaggedPost']],
        ]);
})->group('openapi');

test('Model schema: constraint field attributes', function () {
    $schema = $this->spec['components']['schemas']['TypeHintsPayload'];

    expect($schema['properties']['aPositive'])
        ->toBe(['type' => 'integer', 'exclusiveMinimum' => 0])
        ->and($schema['properties']['aNegative'])
        ->toBe(['type' => 'integer', 'exclusiveMaximum' => 0])
        ->and($schema['properties']['aMin'])
        ->toBe(['type' => 'integer', 'minimum' => 5])
        ->and($schema['properties']['aMax'])
        ->toBe(['type' => 'integer', 'maximum' => 100])
        ->and($schema['properties']['aBetween'])
        ->toBe(['type' => 'integer', 'minimum' => 1, 'maximum' => 10])
        ->and($schema['properties']['aMultipleOf'])
        ->toBe(['type' => 'integer', 'multipleOf' => 5])
        ->and($schema['properties']['aRegex'])
        ->toBe(['type' => 'string', 'pattern' => '^[a-z]+$'])
        ->and($schema['properties']['anIn'])
        ->toBe(['type' => 'string', 'enum' => ['a', 'b', 'c']]);
})->group('openapi');

test('Model schema: Alias, Sensitive and NoSerialize field attributes', function () {
    $properties = $this->spec['components']['schemas']['TypeHintsPayload']['properties'];

    expect($properties)
        ->toHaveKey('aliased_name')
        ->and($properties)
        ->not
        ->toHaveKey('anAliased')
        ->and($properties['aSensitive'])
        ->toBe(['type' => 'string', 'writeOnly' => true])
        ->and($properties['aNoSerialize'])
        ->toBe(['type' => 'string', 'writeOnly' => true]);
})->group('openapi');

test('Model schema: nullable model reference wraps in oneOf', function () {
    $schema = $this->spec['components']['schemas']['TypeHintsPayload'];

    expect($schema['properties']['aNullableModel'])
        ->toBe([
            'oneOf' => [['$ref' => '#/components/schemas/Category'], ['type' => 'null']],
        ]);
})->group('openapi');

test('Model schema: required fields', function () {
    $schema = $this->spec['components']['schemas']['TypeHintsPayload'];

    expect($schema['required'])
        ->toContain('anInt', 'aFloat', 'aString', 'aBool', 'anArray', 'aUnion')
        ->toContain('aBackedEnum', 'aPureEnum', 'aDateTime')
        ->toContain('aSequence', 'aUniqueSequence', 'aSequenceOfUnion', 'aDict', 'aDictOfSequence')
        ->toContain('aUnionAttribute', 'anIntersectionAttribute')
        ->toContain('aPositive', 'aNegative', 'aMin', 'aMax', 'aBetween', 'aMultipleOf', 'aRegex', 'anIn')
        ->toContain('aliased_name', 'aSensitive', 'aNoSerialize')
        ->not->toContain('aNullableUnion', 'aNullable', 'aNullableModel');
})->group('openapi');

test('Model schema: ModelConfigs extra=forbid sets additionalProperties', function () {
    expect($this->spec['components']['schemas']['StrictPayload'])
        ->toHaveKey('additionalProperties', false);
})->group('openapi');

test('Post model schema is registered as a component', function () {
    expect($this->spec['components']['schemas']['Post'])
        ->toBe([
            'type' => 'object',
            'properties' => [
                'ID' => ['type' => ['integer', 'null'], 'exclusiveMinimum' => 0, 'writeOnly' => true],
                'post_author' => ['type' => 'integer', 'exclusiveMinimum' => 0],
                'post_title' => ['type' => 'string'],
                'post_status' => ['type' => 'string', 'enum' => ['publish', 'draft', 'private']],
                'post_type' => ['type' => ['string', 'null'], 'enum' => ['page', 'post', null], 'writeOnly' => true],
            ],
            'required' => ['post_author', 'post_title', 'post_status'],
        ]);
})->group('openapi');
