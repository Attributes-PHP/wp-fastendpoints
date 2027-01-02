---
title: "Unit tests"
---

Unit tests verify individual classes in isolation — without loading WordPress. WordPress functions are mocked
with [Brain Monkey](https://github.com/brain/monkey) and objects with [Mockery](https://github.com/mockery/mockery).

Use unit tests to verify the internal behavior of your own classes (custom middleware, models, helpers). To test
that your **endpoints** work correctly against a real WordPress, write [integration tests](/quick-start/tests/integration) instead.

## Setup

Create a base `TestCase` that boots Brain Monkey and Mockery for every test:

```php title="tests/TestCase.php"
<?php

declare(strict_types=1);

namespace MyPlugin\Tests;

use Brain\Monkey;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

abstract class TestCase extends PHPUnitTestCase
{
    use MockeryPHPUnitIntegration;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }
}
```

Then register it in your Pest configuration file:

```php title="tests/Pest.php"
<?php

use MyPlugin\Tests\TestCase;

uses(TestCase::class)->in('Unit');
```

## Step-by-step example

Given a router file that registers a `posts` endpoint:

```php title="src/Api/Routers/Posts.php"
<?php

use Attributes\Wp\FastEndpoints\Router;

$router = $router ?? new Router('posts');

$router->get('(?P<ID>[\d]+)', function (int $ID) {
    return get_post($ID);
})->hasCap('read');

return $router;
```

Notice the `$router = $router ?? new Router('posts');` line — it allows us to inject a mocked router in tests.

### Step 1: Create the test file

```php title="tests/Unit/PostsApiTest.php"
<?php

declare(strict_types=1);

use Attributes\Wp\FastEndpoints\Endpoint;
use Attributes\Wp\FastEndpoints\Router;

use function Brain\Monkey\Functions\when;
```

### Step 2: Mock WordPress functions and assert endpoint registration

```php title="tests/Unit/PostsApiTest.php"
<?php
test('Retrieve post endpoint is registered with correct permissions', function () {
    // Mock the WordPress function called by the endpoint handler
    when('get_post')->justReturn((object) ['ID' => 1, 'post_title' => 'Hello']);

    // Create an endpoint mock that captures the permission check
    $endpoint = Mockery::mock(Endpoint::class)->makePartial();
    $endpoint->shouldReceive('hasCap')
        ->once()
        ->with('read')
        ->andReturnSelf();

    // Create a router mock that returns our endpoint mock
    $router = Mockery::mock(Router::class);
    $router->shouldReceive('get')
        ->once()
        ->with('(?P<ID>[\d]+)', Mockery::type('callable'))
        ->andReturn($endpoint);

    // Include the router file — it will use our mocked $router
    require ROUTERS_DIR.'/Posts.php';
})->group('api', 'posts');
```

### Step 3: Run the tests

```bash
vendor/bin/pest tests/Unit
```

Or with the composer script:

```bash
composer test:unit
```

## Common patterns

### Mocking WordPress functions

```php
<?php
use function Brain\Monkey\Functions\when;
use function Brain\Monkey\Functions\expect;

// Stub: returns a value whenever called
when('get_post')->justReturn($post);
when('esc_html__')->returnArg();

// Expectation: asserts the function is called with specific arguments
expect('current_user_can')
    ->once()
    ->with('publish_posts')
    ->andReturn(true);
```

### Mocking WordPress hooks

```php
<?php
use function Brain\Monkey\Filters\expectApplied;
use function Brain\Monkey\Actions\expectAdded;

// Filters
expectApplied('fastendpoints_endpoint_args')
    ->once()
    ->with(Mockery::any(), 'my-namespace', 'v1', $endpoint)
    ->andReturn($args);

// Actions
expectAdded('rest_api_init')
    ->once()
    ->with(Mockery::type('callable'));
```

### Using datasets

```php
<?php
test('Endpoint accepts valid capabilities', function (string $capability) {
    $endpoint = new Endpoint('GET', '/my-endpoint', '__return_false');
    $endpoint->hasCap($capability);

    expect($endpoint)->toBeInstanceOf(Endpoint::class);
})->with([
    'create_users',
    'edit_posts',
    'delete_plugins',
])->group('endpoint', 'hasCap');
```

## Tips

- **Mock WordPress functions** with `Functions\when('function_name')->justReturn($value)` for stubs or `Functions\expect('function_name')->once()->with($args)->andReturn($value)` for expectations
- **Mock hooks** with `Filters\expectApplied('hook_name')` and `Actions\expectAdded('hook_name')` from Brain Monkey
- **Use datasets** with `->with([...])` to test multiple input variations without duplicating test bodies
- **Tag tests** with `->group('api', 'posts')` so they can be filtered when running

Please refer to the **[Attributes-PHP/wp-fastendpoints-my-plugin »](https://github.com/Attributes-PHP/wp-fastendpoints-my-plugin)** for full source code.
