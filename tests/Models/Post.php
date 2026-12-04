<?php

namespace Attributes\Wp\FastEndpoints\Tests\Models;

use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Fields\Alias;
use Attributes\Strictify\Fields\Constraints\Positive;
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
    #[Alias('ID'), Positive]
    public ?int $id = null;

    #[Positive]
    public int $postAuthor;

    public string $postTitle;

    public Status $postStatus;

    public ?Type $postType = null;

    public function toDict(bool $includeSensitive = false, bool $useAlias = false, string $mode = 'json'): array
    {
        return array_filter(
            parent::toDict($includeSensitive, $useAlias, $mode),
            static fn (mixed $value): bool => $value !== null,
        );
    }
}
