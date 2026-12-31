<?php

namespace Attributes\Wp\FastEndpoints\Tests\Models;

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
use Attributes\Strictify\Type as StrictifyType;
use DateTimeImmutable;

enum Status: string
{
    case PUBLISH = 'publish';
    case DRAFT = 'draft';
    case PRIVATE = 'private';
}

enum Type: string
{
    case PAGE = 'page';
    case POST = 'post';
}

enum Toggle
{
    case Enabled;
    case Disabled;
}

#[ModelConfigs(aliasGenerator: 'snake', strict: false)]
class Post extends BaseModel
{
    #[Alias('ID'), Positive, NoSerialize]
    public ?int $id = null;

    #[Positive]
    public int $postAuthor;

    public string $postTitle;

    public Status $postStatus;

    #[NoSerialize]
    public ?Type $postType = null;
}

/**
 * Declares a constraint that cannot ever accept the property's type-hint, so
 * strictify rejects the model instead of failing on every payload.
 */
class MalformedPost extends BaseModel
{
    #[Positive]
    public string $postTitle;
}

class Category extends BaseModel
{
    public string $name;
}

class Bulletin extends BaseModel
{
    public string $title;

    #[Sequence(StrictifyType::int)]
    public array $ids;

    #[Dict(key: StrictifyType::string, of: StrictifyType::int)]
    public array $scores;

    public ?Category $category = null;
}

interface PostInterface {}

class IntersectionPayload extends BaseModel implements PostInterface
{
    public string $name;
}

interface Taggable {}

class TaggedPost extends BaseModel implements PostInterface, Taggable
{
    public string $title;
}

#[ModelConfigs(extra: 'forbid')]
class StrictPayload extends BaseModel
{
    public string $name;
}

class TypeHintsPayload extends BaseModel
{
    public int $anInt;

    public float $aFloat;

    public string $aString;

    public bool $aBool;

    public array $anArray;

    public int|float $aUnion;

    public int|string|null $aNullableUnion = null;

    public ?string $aNullable = null;

    public Status $aBackedEnum;

    public Toggle $aPureEnum;

    public DateTimeImmutable $aDateTime;

    #[Sequence(StrictifyType::int)]
    public array $aSequence;

    #[Sequence(StrictifyType::string, uniqueValues: true)]
    public array $aUniqueSequence;

    #[Sequence(of: new Union(StrictifyType::int, StrictifyType::string))]
    public array $aSequenceOfUnion;

    #[Dict(key: StrictifyType::string, of: StrictifyType::int)]
    public array $aDict;

    #[Dict(key: StrictifyType::string, of: new Sequence(StrictifyType::int))]
    public array $aDictOfSequence;

    #[Union(StrictifyType::int, StrictifyType::string)]
    public int|string $aUnionAttribute;

    #[Intersection(Category::class, TaggedPost::class)]
    public TaggedPost $anIntersectionAttribute;

    #[Positive]
    public int $aPositive;

    #[Negative]
    public int $aNegative;

    #[Min(5)]
    public int $aMin;

    #[Max(100)]
    public int $aMax;

    #[Between(1, 10)]
    public int $aBetween;

    #[MultipleOf(5)]
    public int $aMultipleOf;

    #[Regex('/^[a-z]+$/')]
    public string $aRegex;

    #[In('a', 'b', 'c')]
    public string $anIn;

    #[Alias('aliased_name')]
    public string $anAliased;

    #[Sensitive]
    public string $aSensitive;

    #[NoSerialize]
    public string $aNoSerialize;

    public ?Category $aNullableModel = null;
}
