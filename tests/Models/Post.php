<?php

namespace Attributes\Wp\FastEndpoints\Tests\Models;

use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Fields\Alias;
use Attributes\Strictify\Fields\Constraints\Positive;
use Attributes\Strictify\Fields\Dict;
use Attributes\Strictify\Fields\NoSerialize;
use Attributes\Strictify\Fields\Sequence;
use Attributes\Strictify\ModelConfigs;
use Attributes\Strictify\Type as StrictifyType;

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
