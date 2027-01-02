---
title: "Testing"
---

To test our router endpoints we use [Pest PHP](https://pestphp.com/), a testing framework which makes PHP testing
a breeze, together with the **pest-plugin-fastendpoints** plugin which provides helpers specifically designed for
testing FastEndpoints routers. If you prefer another testing framework, the same principles apply.

## Installation

Install the testing dependencies as dev requirements:

```bash
composer require pestphp/pest --dev
composer require attributes-php/pest-plugin-fastendpoints --dev
```

For unit tests we also use [Brain Monkey](https://github.com/brain/monkey) to mock WordPress functions and
[Mockery](https://github.com/mockery/mockery) to mock classes:

```bash
composer require brain/monkey --dev
composer require mockery/mockery --dev
```

## Testing structure

We write three kinds of tests. Our code structure looks like the following:

```text
my-plugin
│   (...)
│
└───src
│       (...)
│
└───tests
    │   bootstrap.php   # Loads WordPress for integration tests
    │   Pest.php        # Pest configuration file
    │
    ├───Unit            # Fast tests, no WordPress runtime needed
    │       PostsApiTest.php
    │
    ├───Integration     # Tests running inside a real WordPress (wp-env)
    │       PostsApiTest.php
    │
    └───Endtoend        # Tests hitting a live WordPress over HTTP (wp-env)
            PostsApiTest.php
```

| Test type | When to use | WordPress runtime | Speed |
|-----------|-------------|-------------------|-------|
| **Unit** | Testing individual classes in isolation (Router, Endpoint, middleware) | No — functions are mocked | Fast |
| **Integration** | Testing endpoints against a real WordPress in-process | Yes — via [wp-env](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/) | Medium |
| **End-to-end** | Testing the full HTTP stack against a live WordPress site | Yes — via wp-env, real HTTP requests | Slow |

## The pest-plugin-fastendpoints helpers

The plugin provides two global helper functions used by integration tests:

- **`rest()`** — a fluent REST client to register routers, dispatch requests and assert responses
- **`factory()`** — WordPress data factories to create users, posts, etc.

```php
<?php
use Attributes\Wp\FastEndpoints\Testing\TestCase;
use function Attributes\Wp\FastEndpoints\Testing\factory;
use function Attributes\Wp\FastEndpoints\Testing\rest;

uses(TestCase::class);

beforeEach(function () {
    rest()->register(require 'Router/Posts.php');
});

test('Retrieving a post', function () {
    $userId = factory()->user->create();
    $postId = factory()->post->create(['post_author' => $userId]);

    rest()
        ->actingAs($userId)
        ->get("/my-plugin/v1/posts/{$postId}")
        ->assertOk()
        ->assertExactJson([
            'post_author' => $userId,
            'post_title' => 'My title',
        ]);
});
```

## Next steps

- [Unit tests](/quick-start/tests/unit) — test classes in isolation with mocked WordPress functions
- [Integration tests](/quick-start/tests/integration) — test endpoints against a real WordPress using `rest()` and `factory()`

Please refer to the **[Attributes-PHP/wp-fastendpoints-my-plugin »](https://github.com/Attributes-PHP/wp-fastendpoints-my-plugin)** for full source code.
