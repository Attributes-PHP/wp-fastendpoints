<?php

namespace Attributes\Wp\FastEndpoints\Tests\Models;

use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Fields\Alias;
use Attributes\Strictify\Fields\Constraints\In;
use Attributes\Strictify\Fields\Constraints\Positive;
use Attributes\Strictify\ModelConfigs;

#[ModelConfigs(aliasGenerator: 'snake', strict: false)]
class Post extends BaseModel
{
    #[Alias('ID'), Positive]
    public ?int $id = null;

    #[Positive]
    public int $postAuthor;

    public string $postTitle;

    #[In('publish', 'draft', 'private')]
    public string $postStatus;

    #[In('page', 'post')]
    public ?string $postType = null;

    public function toDict(bool $includeSensitive = false, bool $useAlias = false): array
    {
        return array_filter(
            parent::toDict($includeSensitive, $useAlias),
            static fn (mixed $value): bool => $value !== null,
        );
    }
}
