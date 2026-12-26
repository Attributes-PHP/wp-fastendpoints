<?php

namespace Attributes\Wp\FastEndpoints\Tests\Models;

use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Fields\Alias;
use Attributes\Strictify\Fields\Constraints\Positive;
use Attributes\Strictify\Fields\NoSerialize;
use Attributes\Strictify\ModelConfigs;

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
