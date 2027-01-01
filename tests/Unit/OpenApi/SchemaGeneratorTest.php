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
use Attributes\Strictify\ModelConfigs;
use Attributes\Wp\FastEndpoints\OpenApi\SchemaGenerator;
use Attributes\Wp\FastEndpoints\Tests\Models\Bulletin;
use Attributes\Wp\FastEndpoints\Tests\Models\Post;
use Attributes\Wp\FastEndpoints\Tests\Models\Toggle;
use Attributes\Wp\FastEndpoints\Tests\Models\TypeHintsPayload;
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

#[ModelConfigs(aliasGenerator: 'camel')]
class CamelFixture extends BaseModel
{
    public string $post_title;

    public ?int $post_author = null;
}

#[ModelConfigs(aliasGenerator: 'kebab')]
class KebabFixture extends BaseModel
{
    public string $post_title;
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
                'ID' => ['type' => ['integer', 'null'], 'exclusiveMinimum' => 0, 'writeOnly' => true],
                'post_author' => ['type' => 'integer', 'exclusiveMinimum' => 0],
                'post_title' => ['type' => 'string'],
                'post_status' => ['type' => 'string', 'enum' => ['publish', 'draft', 'private']],
                'post_type' => ['type' => ['string', 'null'], 'enum' => ['page', 'post', null], 'writeOnly' => true],
            ],
            'required' => ['post_author', 'post_title', 'post_status'],
        ]);
})->group('openapi', 'schema');

test('NoSerialize and Sensitive properties stay in the schema as write-only', function () {
    $generator = new SchemaGenerator;
    $generator->forModel(Post::class);
    $generator->forModel(TypeHintsPayload::class);

    expect($generator->getComponents()['Post']['properties']['ID']['writeOnly'])
        ->toBeTrue()
        ->and($generator->getComponents()['Post']['properties']['post_type']['writeOnly'])
        ->toBeTrue()
        ->and($generator->getComponents()['TypeHintsPayload']['properties']['aSensitive'])
        ->toBe(['type' => 'string', 'writeOnly' => true])
        ->and($generator->getComponents()['TypeHintsPayload']['properties']['aNoSerialize'])
        ->toBe(['type' => 'string', 'writeOnly' => true])
        ->and($generator->getComponents()['TypeHintsPayload']['required'])
        ->toContain('aSensitive', 'aNoSerialize');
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
                    'oneOf' => [['$ref' => '#/components/schemas/Category'], ['type' => 'null']],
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
                'note' => ['type' => ['string', 'null']],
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
            'oneOf' => [['$ref' => '#/components/schemas/NodeFixture'], ['type' => 'null']],
        ]);
})->group('openapi', 'schema');

test('ModelConfigs alias generator camel renames properties', function () {
    $generator = new SchemaGenerator;
    $generator->forModel(CamelFixture::class);

    expect($generator->getComponents()['CamelFixture'])
        ->toBe([
            'type' => 'object',
            'properties' => [
                'postTitle' => ['type' => 'string'],
                'postAuthor' => ['type' => ['integer', 'null']],
            ],
            'required' => ['postTitle'],
        ]);
})->group('openapi', 'schema');

test('ModelConfigs alias generator kebab renames properties', function () {
    $generator = new SchemaGenerator;
    $generator->forModel(KebabFixture::class);

    expect($generator->getComponents()['KebabFixture'])
        ->toBe([
            'type' => 'object',
            'properties' => [
                'post-title' => ['type' => 'string'],
            ],
            'required' => ['post-title'],
        ]);
})->group('openapi', 'schema');
