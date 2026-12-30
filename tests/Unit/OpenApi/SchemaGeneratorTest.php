<?php

/**
 * Holds tests for the SchemaGenerator class.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Tests\Unit\OpenApi;

use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Fields\Constraints\In;
use Attributes\Strictify\Fields\Constraints\Regex;
use Attributes\Wp\FastEndpoints\OpenApi\SchemaGenerator;
use Attributes\Wp\FastEndpoints\Tests\Models\Bulletin;
use Attributes\Wp\FastEndpoints\Tests\Models\Post;
use Attributes\Wp\FastEndpoints\Tests\Models\Toggle;
use Brain\Monkey;

beforeEach(function () {
    Monkey\setUp();
});

afterEach(function () {
    Monkey\tearDown();
});

class OpenApiFixture extends BaseModel
{
    public int|float $ratio;

    public ?string $note = null;

    #[Regex('/^[a-z]+$/')]
    public string $slug;

    #[In('a', 'b')]
    public string $letter;

    public Toggle $toggle;
}

class NodeFixture extends BaseModel
{
    public string $name;

    public ?NodeFixture $child = null;
}

mutates(SchemaGenerator::class);

test('Model schema derives properties, aliases, enums and constraints from the model', function () {
    $generator = new SchemaGenerator;

    expect($generator->forModel(Post::class))
        ->toBe(['$ref' => '#/components/schemas/Post'])
        ->and($generator->getComponents()['Post'])
        ->toBe([
            'type' => 'object',
            'properties' => [
                'post_author' => ['type' => 'integer', 'minimum' => 0, 'exclusiveMinimum' => true],
                'post_title' => ['type' => 'string'],
                'post_status' => ['type' => 'string', 'enum' => ['publish', 'draft', 'private']],
            ],
            'required' => ['post_author', 'post_title', 'post_status'],
        ]);
})->group('openapi', 'schema');

test('NoSerialize properties are left out of the schema', function () {
    $generator = new SchemaGenerator;
    $generator->forModel(Post::class);

    expect($generator->getComponents()['Post']['properties'])->not->toHaveKeys(['ID', 'post_type']);
})->group('openapi', 'schema');

test('Nested models, sequences, dicts and nullable references', function () {
    $generator = new SchemaGenerator;
    $generator->forModel(Bulletin::class);

    expect($generator->getComponents()['Bulletin'])
        ->toBe([
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string'],
                'ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                'scores' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                'category' => [
                    'allOf' => [['$ref' => '#/components/schemas/Category']],
                    'nullable' => true,
                ],
            ],
            'required' => ['title', 'ids', 'scores'],
        ])
        ->and($generator->getComponents()['Category']['properties'])
        ->toBe(['name' => ['type' => 'string']]);
})->group('openapi', 'schema');

test('Union types, nullable types, regex, in and pure enums', function () {
    $generator = new SchemaGenerator;
    $generator->forModel(OpenApiFixture::class);

    expect($generator->getComponents()['OpenApiFixture'])
        ->toBe([
            'type' => 'object',
            'properties' => [
                'ratio' => ['oneOf' => [['type' => 'integer'], ['type' => 'number']]],
                'note' => ['type' => 'string', 'nullable' => true],
                'slug' => ['type' => 'string', 'pattern' => '^[a-z]+$'],
                'letter' => ['type' => 'string', 'enum' => ['a', 'b']],
                'toggle' => ['type' => 'string', 'enum' => ['Enabled', 'Disabled']],
            ],
            'required' => ['ratio', 'slug', 'letter', 'toggle'],
        ]);
})->group('openapi', 'schema');

test('Recursive models resolve to a reference without looping', function () {
    $generator = new SchemaGenerator;
    $generator->forModel(NodeFixture::class);

    expect($generator->getComponents()['NodeFixture']['properties']['child'])
        ->toBe([
            'allOf' => [['$ref' => '#/components/schemas/NodeFixture']],
            'nullable' => true,
        ]);
})->group('openapi', 'schema');
