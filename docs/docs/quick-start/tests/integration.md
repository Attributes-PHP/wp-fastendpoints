---
title: "Integration tests"
---

Integration tests run your endpoints against a **real WordPress** instance, powered by
[wp-env](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/) (WordPress + database
inside Docker). The **pest-plugin-fastendpoints** plugin provides a fluent `rest()` helper and `factory()` data
factories that make writing these tests straightforward.

## Prerequisites

1. **Docker** must be installed and running
2. **Node.js** and **npm** for wp-env

## Step 1: Install dependencies

```bash
composer require attributes-php/pest-plugin-fastendpoints --dev
npm install --save-dev @wordpress/env
```

## Step 2: Configure wp-env

Create a `.wp-env.test.json` file that maps your plugin into the test environment:

```json title=".wp-env.test.json"
{
    "$schema": "https://schemas.wp.org/trunk/wp-env.json",
    "phpVersion": "8.3",
    "port": 8889,
    "mappings": {
        "wp-content/plugins/my-plugin": "."
    }
}
```

## Step 3: Add npm scripts

Add scripts to start the environment and run integration tests inside it:

```json title="package.json"
{
    "scripts": {
        "wp-env-test": "wp-env --config .wp-env.test.json",
        "test:integration": "npm run wp-env-test -- start && npm run wp-env-test -- run --env-cwd='wp-content/plugins/my-plugin' wordpress vendor/bin/pest --colors=always --group=integration"
    }
}
```

## Step 4: Configure Pest

Tag your integration tests with the `integration` group in `tests/Pest.php`:

```php title="tests/Pest.php"
<?php

uses()->group('integration')->in('Integration');
```

## Step 5: Create a bootstrap file

The bootstrap loads WordPress when running inside wp-env:

```php title="tests/bootstrap.php"
<?php

if (getenv('WP_TESTS_DIR') !== false && file_exists(getenv('WP_TESTS_DIR').'/includes/bootstrap.php')) {
    require_once getenv('WP_TESTS_DIR').'/includes/bootstrap.php';
    return;
}

// Fail with a helpful message when WordPress is not available
if (in_array('--group=integration', $GLOBALS['argv'] ?? [], true)) {
    echo PHP_EOL,
        'ERROR: Integration tests require the wp-env test environment to be running.'.PHP_EOL,
        'Start it with: npm install && npm run test:integration'.PHP_EOL,
        PHP_EOL;
    exit(1);
}
```

Reference it in `phpunit.xml`:

```xml title="phpunit.xml"
<phpunit bootstrap="tests/bootstrap.php" colors="true">
    <!-- ... -->
</phpunit>
```

## Step 6: Write your first integration test

Given a router file that returns a `$router` instance:

```php title="src/Api/Routers/Posts.php"
<?php

use Attributes\Wp\FastEndpoints\Router;

$router = new Router('posts', 'v1');

$router->get('(?P<ID>[\d]+)', function (int $ID) {
    return get_post($ID);
})
    ->returns(Post::class)
    ->hasCap('read');

return $router;
```

The integration test uses three things from **pest-plugin-fastendpoints**:

| Helper | Purpose |
|--------|---------|
| `TestCase` | Base test case — sets up and tears down the REST server around each test |
| `rest()` | Fluent REST client — registers routers, dispatches requests, asserts responses |
| `factory()` | Data factories — creates users, posts, and other WordPress fixtures |

```php title="tests/Integration/PostsApiTest.php"
<?php

declare(strict_types=1);

use Attributes\Wp\FastEndpoints\Testing\TestCase;

use function Attributes\Wp\FastEndpoints\Testing\factory;
use function Attributes\Wp\FastEndpoints\Testing\rest;

uses(TestCase::class);

beforeEach(function () {
    rest()->register(require ROUTERS_DIR.'/Posts.php');
});

test('Retrieving a post by id', function () {
    $userId = factory()->user->create();
    $postId = factory()->post->create([
        'post_author' => $userId,
        'post_title' => 'My title',
    ]);

    rest()
        ->actingAs($userId)
        ->get("/posts/v1/{$postId}")
        ->assertOk()
        ->assertExactJson([
            'post_author' => $userId,
            'post_title' => 'My title',
            'post_status' => 'publish',
        ]);
})->group('api', 'posts');
```

## Step 7: Run the tests

```bash
npm run test:integration
```

To test against a specific WordPress version, set the `WP_ENV_CORE` environment variable:

```bash
WP_ENV_CORE=https://wordpress.org/wordpress-6.0.18.zip npm run test:integration
```

---

## The `rest()` helper — API reference

### Registering routers

```php
<?php
// Register a single router
rest()->register($router);

// Register multiple routers under a parent namespace
$appRouter = new Router('my-plugin', 'v1');
$appRouter->includeRouter($postsRouter);
$appRouter->includeRouter($actionsRouter);
rest()->register($appRouter);
```

### Inspecting registered routes

```php
<?php
$routes = rest()->routes();

expect($routes)
    ->toBeArray()
    ->toHaveKeys([
        '/my-plugin/v1',
        '/my-plugin/v1/posts/(?P<ID>[\\d]+)',
    ]);
```

### Making requests

```php
<?php
// GET request
rest()->get('/my-plugin/v1/posts/10');

// GET with query parameters
rest()->get('/my-plugin/v1/posts', [
    'query' => ['search' => 'hello', 'per_page' => 10],
]);

// POST with JSON body
rest()->post('/my-plugin/v1/posts', [
    'json' => ['post_title' => 'Hello', 'post_status' => 'publish'],
]);

// POST with form body
rest()->post('/my-plugin/v1/posts', [
    'body' => ['post_title' => 'Hello'],
]);

// PUT with JSON body
rest()->putJson("/my-plugin/v1/posts/{$postId}", [
    'post_title' => 'Updated title',
]);

// DELETE request
rest()->delete("/my-plugin/v1/posts/{$postId}");

// Generic request with any method
rest()->request('GET', '/my-plugin/v1/posts', [
    'query' => ['post' => 10],
    'headers' => ['X-Custom' => 'value'],
    'cookies' => ['session' => 'abc'],
    'files' => ['my_file' => ['full_path' => 'hello-world.txt']],
]);
```

### Authenticating as a user

```php
<?php
$userId = factory()->user->create();

rest()
    ->actingAs($userId)
    ->get('/my-plugin/v1/posts');
```

### Response assertions

```php
<?php
$response = rest()->get('/my-plugin/v1/posts/10');

$response->assertOk();                    // 200
$response->assertForbidden();             // 403
$response->assertUnauthorized();          // 401
$response->assertStatus(204);             // any status code
$response->assertExactJson([...]);        // exact JSON match
$response->assertJson([...]);             // subset JSON match
$data = $response->json();                // raw decoded JSON
```

## The `factory()` helper — API reference

```php
<?php
// Create a single user
$userId = factory()->user->create();

// Create multiple users
$userIds = factory()->user->create_many(3);

// Create a post with specific fields
$postId = factory()->post->create([
    'post_author' => $userId,
    'post_title' => 'My title',
    'post_status' => 'publish',
]);
```

## Complete example: testing permissions

```php title="tests/Integration/PostsApiTest.php"
<?php

declare(strict_types=1);

use Attributes\Wp\FastEndpoints\Testing\TestCase;

use function Attributes\Wp\FastEndpoints\Testing\factory;
use function Attributes\Wp\FastEndpoints\Testing\rest;

uses(TestCase::class);

beforeEach(function () {
    rest()->register(require ROUTERS_DIR.'/Posts.php');
});

test('Retrieving a post by id', function () {
    $userId = factory()->user->create();
    $postId = factory()->post->create(['post_author' => $userId]);

    rest()
        ->actingAs($userId)
        ->get("/posts/v1/{$postId}")
        ->assertOk();
})->group('api', 'posts');

test('Trying to retrieve a post without permissions', function () {
    $postId = factory()->post->create();

    rest()
        ->get("/posts/v1/{$postId}")
        ->assertForbidden()
        ->assertExactJson([
            'code' => 403,
            'message' => 'Not enough permissions',
            'data' => ['status' => 403],
        ]);
})->group('api', 'posts');

test('Updating a post', function () {
    $userId = factory()->user->create();
    $user = get_user_by('id', $userId);
    $user->add_cap('edit_published_posts');
    $postId = factory()->post->create(['post_author' => $userId]);

    rest()
        ->actingAs($userId)
        ->putJson("/posts/v1/{$postId}", [
            'post_author' => $userId,
            'post_title' => 'Updated title',
            'post_status' => 'publish',
        ])
        ->assertStatus(204);
})->group('api', 'posts');

test('Deleting a post', function () {
    $userId = factory()->user->create();
    $user = get_user_by('id', $userId);
    $user->add_cap('delete_published_posts');
    $postId = factory()->post->create(['post_author' => $userId]);

    rest()
        ->actingAs($userId)
        ->delete("/posts/v1/{$postId}")
        ->assertOk();
})->group('api', 'posts');
```

Please refer to the **[Attributes-PHP/wp-fastendpoints-my-plugin »](https://github.com/Attributes-PHP/wp-fastendpoints-my-plugin)** for full source code.
