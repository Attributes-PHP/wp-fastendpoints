<?php

/**
 * Holds logic to convert strictify models and type-hints into OpenAPI schemas
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\OpenApi;

use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Fields\Alias;
use Attributes\Strictify\Fields\Constraints\Between;
use Attributes\Strictify\Fields\Constraints\In;
use Attributes\Strictify\Fields\Constraints\Max;
use Attributes\Strictify\Fields\Constraints\Min;
use Attributes\Strictify\Fields\Constraints\MultipleOf;
use Attributes\Strictify\Fields\Constraints\Negative;
use Attributes\Strictify\Fields\Constraints\Positive;
use Attributes\Strictify\Fields\Constraints\Regex;
use Attributes\Strictify\Fields\Dict;
use Attributes\Strictify\Fields\Intersection;
use Attributes\Strictify\Fields\NoSerialize;
use Attributes\Strictify\Fields\Sensitive;
use Attributes\Strictify\Fields\Sequence;
use Attributes\Strictify\Fields\Union;
use Attributes\Strictify\ModelConfigs;
use Attributes\Strictify\Type;
use BackedEnum;
use DateTimeInterface;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionEnum;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use UnitEnum;

use function array_key_exists;
use function array_map;
use function enum_exists;
use function is_int;
use function is_string;
use function is_subclass_of;
use function lcfirst;
use function preg_match;
use function preg_replace;
use function str_replace;
use function strtolower;
use function ucwords;

/**
 * Derives OpenAPI schemas from the same metadata strictify validates against:
 * type-hints, field attributes and model configs. Models are registered as
 * components and referenced through $ref, so recursive models are supported.
 */
final class SchemaGenerator
{
    /**
     * Component schemas collected while generating, keyed by class short name
     *
     * @var array<string, array>
     */
    private array $components = [];

    /**
     * Retrieves the component schemas collected so far
     *
     * @return array<string, array>
     */
    public function getComponents(): array
    {
        return $this->components;
    }

    /**
     * Retrieves the schema of a strictify model, registering it as a component
     *
     * @param  string  $class  A BaseModel subclass.
     */
    public function forModel(string $class): array
    {
        $name = (new ReflectionClass($class))->getShortName();
        if (! array_key_exists($name, $this->components)) {
            // Files the name first so recursive models resolve to a $ref
            $this->components[$name] = [];
            $this->components[$name] = $this->modelSchema(new ReflectionClass($class));
        }

        return ['$ref' => "#/components/schemas/$name"];
    }

    /**
     * Retrieves the schema for a reflected type, refined by the field
     * attributes declared next to it (Sequence, Dict, Union, constraints)
     *
     * @param  array<ReflectionAttribute>  $attributes  Attributes declared on the property or parameter.
     */
    public function forType(?ReflectionType $type, array $attributes = []): array
    {
        $schema = $this->typeSchema($type);

        foreach ($attributes as $attribute) {
            $instance = $attribute->newInstance();
            match (true) {
                $instance instanceof Sequence => $schema = $this->sequenceSchema($instance),
                $instance instanceof Dict => $schema = $this->dictSchema($instance),
                $instance instanceof Union => $schema = [
                    'oneOf' => array_map($this->specSchema(...), $instance->of),
                ],
                $instance instanceof Intersection => $schema = [
                    'allOf' => array_map($this->specSchema(...), $instance->of),
                ],
                $instance instanceof Positive => $schema += ['exclusiveMinimum' => 0],
                $instance instanceof Negative => $schema += ['exclusiveMaximum' => 0],
                $instance instanceof Min => $schema['minimum'] = $instance->value,
                $instance instanceof Max => $schema['maximum'] = $instance->value,
                $instance instanceof Between => $schema += [
                    'minimum' => $instance->min,
                    'maximum' => $instance->max,
                ],
                $instance instanceof MultipleOf => $schema['multipleOf'] = $instance->value,
                $instance instanceof Regex => $schema['pattern'] = $this->pattern($instance->regex),
                $instance instanceof In => $schema['enum'] = $instance->values,
                default => null,
            };
        }

        return $schema;
    }

    /**
     * Builds the component schema of a model from its public properties
     *
     * @param  ReflectionClass<BaseModel>  $class
     */
    private function modelSchema(ReflectionClass $class): array
    {
        $configs = ($class->getAttributes(ModelConfigs::class)[0] ?? null)?->newInstance();
        $generator = $configs?->getAliasGenerator();

        $properties = [];
        $required = [];
        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }

            $name = $this->fieldName($property, $generator);
            $schema = $this->forType($property->getType(), $property->getAttributes());

            // A declared default is documented in the schema: it is the value
            // hydration falls back to when the payload omits the key. A null
            // default is already expressed by the nullable type, so it is left out.
            if ($property->hasDefaultValue() && $property->getDefaultValue() !== null) {
                $schema['default'] = $property->getDefaultValue();
            }

            // Responses never serialize these properties (ResponseMiddleware),
            // but requests still hydrate them, so they stay in the schema as
            // write-only: accepted in a request payload, never sent back
            if (
                $property->getAttributes(NoSerialize::class) !== []
                || $property->getAttributes(Sensitive::class) !== []
            ) {
                $schema['writeOnly'] = true;
            }

            $properties[$name] = $schema;

            $type = $property->getType();
            if (! $property->hasDefaultValue() && ! ($type?->allowsNull() ?? true)) {
                $required[] = $name;
            }
        }

        $schema = [
            'type' => 'object',
            'properties' => $properties,
        ];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        if ($configs?->getExtra() === 'forbid') {
            $schema['additionalProperties'] = false;
        }

        return $schema;
    }

    /**
     * Retrieves the schema of a reflected type-hint
     */
    private function typeSchema(?ReflectionType $type): array
    {
        if ($type === null) {
            return [];
        }

        if ($type instanceof ReflectionUnionType) {
            $arms = array_map($this->typeSchema(...), $type->getTypes());

            return count($arms) === 1 ? $arms[0] : ['oneOf' => $arms];
        }

        if ($type instanceof ReflectionIntersectionType) {
            return ['allOf' => array_map($this->typeSchema(...), $type->getTypes())];
        }

        /** @var ReflectionNamedType $type */
        $schema = $this->namedTypeSchema($type);

        if ($type->getName() === 'null') {
            return $schema;
        }

        return $type->allowsNull() ? $this->makeNullable($schema) : $schema;
    }

    /**
     * Retrieves the schema of a single named type
     */
    private function namedTypeSchema(ReflectionNamedType $type): array
    {
        $name = $type->getName();
        if ($type->isBuiltin()) {
            return match ($name) {
                'int' => ['type' => 'integer'],
                'float' => ['type' => 'number'],
                'string' => ['type' => 'string'],
                'bool', 'true', 'false' => ['type' => 'boolean'],
                'array', 'iterable' => ['type' => 'array'],
                'object' => ['type' => 'object'],
                'null' => ['type' => 'null'],
                default => [],
            };
        }

        if (is_subclass_of($name, BaseModel::class)) {
            return $this->forModel($name);
        }

        if (enum_exists($name)) {
            return $this->enumSchema($name);
        }

        if (is_subclass_of($name, DateTimeInterface::class)) {
            return ['type' => 'string', 'format' => 'date-time'];
        }

        return [];
    }

    /**
     * Retrieves the schema of an enum: its backing values, or the case names
     * for pure enums, which is what strictify serializes them to
     *
     * @param  class-string<UnitEnum>  $class
     */
    private function enumSchema(string $class): array
    {
        $enum = new ReflectionEnum($class);
        if ($enum->isSubclassOf(BackedEnum::class)) {
            $backingType = $enum->getBackingType()?->getName();

            return [
                'type' => $backingType === 'int' ? 'integer' : 'string',
                'enum' => array_map(
                    static fn (BackedEnum $case): int|string => $case->value,
                    $class::cases(),
                ),
            ];
        }

        return [
            'type' => 'string',
            'enum' => array_map(
                static fn (UnitEnum $case): string => $case->name,
                $class::cases(),
            ),
        ];
    }

    /**
     * Retrieves the schema of a Sequence field attribute
     */
    private function sequenceSchema(Sequence $sequence): array
    {
        $schema = [
            'type' => 'array',
            'items' => $this->specSchema($sequence->of),
        ];
        if ($sequence->uniqueValues) {
            $schema['uniqueItems'] = true;
        }

        return $schema;
    }

    /**
     * Retrieves the schema of a Dict field attribute. JSON object keys are
     * always strings, so the key type is not represented.
     */
    private function dictSchema(Dict $dict): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => $this->specSchema($dict->of),
        ];
    }

    /**
     * Retrieves the schema of a Sequence/Dict/Union arm declaration
     */
    private function specSchema(mixed $spec): array
    {
        return match (true) {
            $spec instanceof Type => $this->typeEnumSchema($spec),
            $spec instanceof Sequence => $this->sequenceSchema($spec),
            $spec instanceof Dict => $this->dictSchema($spec),
            $spec instanceof Union => ['oneOf' => array_map($this->specSchema(...), $spec->of)],
            $spec instanceof Intersection => ['allOf' => array_map($this->specSchema(...), $spec->of)],
            is_int($spec) => ($enum = Type::tryFrom($spec)) ? $this->typeEnumSchema($enum) : [],
            is_string($spec) && is_subclass_of($spec, BaseModel::class) => $this->forModel($spec),
            is_string($spec) && enum_exists($spec) => $this->enumSchema($spec),
            default => [],
        };
    }

    /**
     * Retrieves the schema of a strictify Type enum case
     */
    private function typeEnumSchema(Type $type): array
    {
        return match ($type) {
            Type::int => ['type' => 'integer'],
            Type::float => ['type' => 'number'],
            Type::string => ['type' => 'string'],
            Type::bool => ['type' => 'boolean'],
            Type::sequence => ['type' => 'array'],
            Type::dict, Type::object => ['type' => 'object'],
            Type::null => ['type' => 'null'],
        };
    }

    /**
     * Adds nullability to a schema using OpenAPI 3.1 type arrays. A null arm
     * is appended to the type array for plain schemas, added to the enum values
     * for enumerations, and expressed as a oneOf option for $ref schemas.
     */
    private function makeNullable(array $schema): array
    {
        if (array_key_exists('$ref', $schema)) {
            return ['oneOf' => [$schema, ['type' => 'null']]];
        }

        if (isset($schema['type']) && is_string($schema['type'])) {
            $schema['type'] = [$schema['type'], 'null'];
            if (isset($schema['enum']) && is_array($schema['enum'])) {
                $schema['enum'][] = null;
            }

            return $schema;
        }

        return ['oneOf' => [$schema, ['type' => 'null']]];
    }

    /**
     * Resolves the payload name of a property or parameter: the Alias
     * attribute wins, then the alias generator, then the declared name
     */
    public function fieldName(ReflectionProperty|ReflectionParameter $reflection, ?string $generator): string
    {
        $alias = $reflection->getAttributes(Alias::class)[0] ?? null;
        if ($alias !== null) {
            $arguments = $alias->getArguments();

            return $arguments[0] ?? $arguments['name'];
        }

        return match ($generator) {
            'snake' => strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $reflection->getName())),
            'kebab' => str_replace('_', '-', $this->fieldName($reflection, 'snake')),
            'pascal' => str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $reflection->getName()))),
            'camel' => lcfirst($this->fieldName($reflection, 'pascal')),
            default => $reflection->getName(),
        };
    }

    /**
     * Strips the delimiters and modifiers of a PHP regex, which OpenAPI
     * patterns do not carry
     */
    private function pattern(string $regex): string
    {
        if (preg_match('/^([^a-zA-Z0-9\s])((?:\\\\.|(?!\1).)*)\1[a-zA-Z]*$/s', $regex, $matches)) {
            return $matches[2];
        }

        return $regex;
    }
}
