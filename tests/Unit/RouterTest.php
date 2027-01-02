<?php

/**
 * Holds tests for the Router class.
 *
 * @since 0.9.0
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Tests\Unit\Schemas;

use Attributes\Strictify\Depends;
use Attributes\Wp\FastEndpoints\Contracts\Http\Router as RouterContract;
use Attributes\Wp\FastEndpoints\Endpoint;
use Attributes\Wp\FastEndpoints\Router;
use Attributes\Wp\FastEndpoints\Tests\Helpers\Helpers;
use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Exception;
use Mockery;
use TypeError;

use function Attributes\Strictify\call;

beforeEach(function () {
    Depends::cacheScope(per: 'run');
    Depends::cacheClear();
    Monkey\setUp();
});

afterEach(function () {
    Monkey\tearDown();
});

dataset('http_methods', [
    'GET',
    'POST',
    'PUT',
    'PATCH',
    'DELETE',
]);

// Constructor

mutates(Router::class);

test('Creating Router instance', function () {
    $router = new Router;
    expect($router)->toBeInstanceOf(Router::class);
    $router = new Router('my-api', 'v45');
    expect($router)->toBeInstanceOf(Router::class);
})->group('router', 'constructor');

test('Creating a Router instance with invalid parameters', function ($api, $version) {
    expect(function () use ($api, $version) {
        new Router($api, $version);
    })->toThrow(TypeError::class);
})->with([
    ['', []],
    [[], ''],
    [1, ''],
    ['', 1],
])->group('router', 'constructor');

// REST endpoints

test('Create a REST endpoint', function (
    string $method,
    string $api,
    string $version,
    string $route,
    ?array $args = [],
    $override = false,
) {
    $router = new Router($api, $version);
    $endpoint = $router->{strtolower($method)}(
        $route,
        function ($request) {
            return 'endpoint-success';
        },
        $args,
        $override,
    );
    expect($endpoint)
        ->toBeInstanceOf(Endpoint::class)
        ->and(Helpers::getNonPublicClassProperty($endpoint, 'method'))
        ->toBe($method)
        ->and(Helpers::getNonPublicClassProperty($endpoint, 'route'))
        ->toBe($route)
        ->and(Helpers::getNonPublicClassProperty($endpoint, 'handler')(null))
        ->toBe('endpoint-success')
        ->and(Helpers::getNonPublicClassProperty($endpoint, 'args'))
        ->toBe($args)
        ->and(Helpers::getNonPublicClassProperty($endpoint, 'override'))
        ->toBe($override)
        ->and(Helpers::getNonPublicClassProperty($router, 'endpoints'))
        ->toMatchArray([$endpoint]);
})
    ->with('http_methods')
    ->with([
        ['my-api2', 'v2', 'my-custom-route2'],
        ['my-api3', 'v3', '/my-custom-route3', ['my-custom-arg' => 'hello'], true],
        ['my-api4', '/v4', 'my-custom-route4'],
        ['my-api5', '/v5', '/my-custom-route5'],
    ])
    ->group('router', 'endpoints');

// Sub routers

test('Include sub-routers', function () {
    $mainRouter = new Router('my-api', 'v1');
    $readyzEndpoint = $mainRouter->get('readyz', function ($request) {
        return 'I am ready';
    });
    $usersRouter = new Router('users');
    $user123Endpoint = $usersRouter->get('123', function ($request) {
        return 'User id: 123';
    });
    $currentUserEndpoint = $usersRouter->get('current-user', function ($request) {
        return 'Current user';
    });
    $mainRouter->includeRouter($usersRouter);
    expect($mainRouter->getEndpoints())
        ->toMatchArray([$readyzEndpoint])
        ->and($usersRouter->getEndpoints())
        ->toMatchArray([$user123Endpoint, $currentUserEndpoint])
        ->and($mainRouter->getSubRouters())
        ->toMatchArray([$usersRouter]);
})->group('router', 'includeRouter');

// Router namespace

test('Get router namespace', function (string $api, string $version) {
    $apiNamespace = 'my-api/v3';
    $router = new Router($api, $version);
    expect(Helpers::invokeNonPublicClassMethod($router, 'getNamespace'))->toBe($apiNamespace);
    $this->assertSame(Filters\applied('fastendpoints_router_namespace'), 1);
    $subRouter = new Router('users', 'v87');
    expect(Helpers::invokeNonPublicClassMethod($subRouter, 'getNamespace'))->toBe('users/v87');
    $this->assertSame(Filters\applied('fastendpoints_router_namespace'), 2);
    $router->includeRouter($subRouter);
    expect(Helpers::invokeNonPublicClassMethod($subRouter, 'getNamespace'))->toBe($apiNamespace);
    $this->assertSame(Filters\applied('fastendpoints_router_namespace'), 2);
    $subSubRouter = new Router('myself', 'v100');
    expect(Helpers::invokeNonPublicClassMethod($subSubRouter, 'getNamespace'))->toBe('myself/v100');
    $this->assertSame(Filters\applied('fastendpoints_router_namespace'), 3);
    $subRouter->includeRouter($subSubRouter);
    expect(Helpers::invokeNonPublicClassMethod($subSubRouter, 'getNamespace'))->toBe($apiNamespace);
    $this->assertSame(Filters\applied('fastendpoints_router_namespace'), 3);
})->with([
    ['my-api', 'v3'],
    ['my-api/', 'v3/'],
    ['/my-api/', '/v3'],
    ['/my-api/', '/v3/'],
])->group('router', 'getNamespace');

// Router REST path

test('Get router REST path', function (string $api, string $version) {
    $router = new Router($api, $version);
    expect(Helpers::invokeNonPublicClassMethod($router, 'getRestBase'))->toBe('');
    $this->assertSame(Filters\applied('fastendpoints_router_rest_base'), 0);
    $subRouter = new Router('users', 'v87');
    expect(Helpers::invokeNonPublicClassMethod($subRouter, 'getRestBase'))->toBe('');
    $this->assertSame(Filters\applied('fastendpoints_router_rest_base'), 0);
    $router->includeRouter($subRouter);
    expect(Helpers::invokeNonPublicClassMethod($subRouter, 'getRestBase'))->toBe('users/v87');
    $this->assertSame(Filters\applied('fastendpoints_router_rest_base'), 1);
    $subSubRouter = new Router('myself', 'v100');
    expect(Helpers::invokeNonPublicClassMethod($subSubRouter, 'getRestBase'))->toBe('');
    $this->assertSame(Filters\applied('fastendpoints_router_rest_base'), 1);
    $subRouter->includeRouter($subSubRouter);
    expect(Helpers::invokeNonPublicClassMethod($subSubRouter, 'getRestBase'))->toBe('myself/v100');
    $this->assertSame(Filters\applied('fastendpoints_router_rest_base'), 2);
})->with([
    ['my-api', 'v3'],
    ['my-api/', 'v3/'],
    ['/my-api/', '/v3'],
    ['/my-api/', '/v3/'],
])->group('router', 'getRestBase');

// Register endpoints

test('Register endpoints', function () {
    $permissionCallable = fn () => true;
    $endpointMock1 = Mockery::mock(Endpoint::class);
    $endpointMock1->expects()->depends(['router-plugin']);
    $endpointMock1->expects()->setInheritPermissionHandlers([$permissionCallable]);
    $endpointMock1->expects()->register('custom-api/v3', '');
    $endpointMock1->expects()->setDefinitions([]);

    $endpointMock2 = Mockery::mock(Endpoint::class);
    $endpointMock2->expects()->depends(['router-plugin']);
    $endpointMock2->expects()->setInheritPermissionHandlers([$permissionCallable]);
    $endpointMock2->expects()->register('custom-api/v3', '');
    $endpointMock2->expects()->setDefinitions([]);

    $router = new Router('custom-api', 'v3');
    $router->depends('router-plugin');
    $router->permission($permissionCallable);
    Helpers::setNonPublicClassProperty($router, 'endpoints', [$endpointMock1, $endpointMock2]);
    expect(Helpers::getNonPublicClassProperty($router, 'registered'))->toBeFalse();
    $router->registerEndpoints();
    expect(Helpers::getNonPublicClassProperty($router, 'registered'))->toBeTrue();
})->group('router', 'registerEndpoints');

test('Resolves permission handlers once when registering endpoints', function () {
    Functions\when('register_rest_route')->justReturn(true);
    $router = new class('custom-api', 'v3') extends Router {
        public int $permissionHandlerResolutions = 0;

        protected function getPermissionHandlers(): array
        {
            $this->permissionHandlerResolutions++;

            return [];
        }
    };
    $router->get('/one', '__return_true');
    $router->get('/two', '__return_true');

    $router->registerEndpoints();

    expect($router->permissionHandlerResolutions)->toBe(1);
})->group('router', 'registerEndpoints');

test('Builds a cached dependency once per request', function () {
    $router = new Router('custom-api', 'v3');
    $router->registerEndpoints();

    $builds = 0;
    $build = function () use (&$builds) {
        return call(
            fn (#[Depends(useCache: true)] int $next) => $next,
            [],
            [
                'next' => function () use (&$builds) {
                    $builds++;

                    return $builds;
                },
            ],
        );
    };

    expect($build())
        ->toBe(1)
        ->and($build())
        ->toBe(1)
        ->and($builds)
        ->toBe(1);
})->group('router', 'registerEndpoints');

// Register router

test('Skipping registering a router via hook', function () {
    Filters\expectApplied('fastendpoints_is_to_register')
        ->once()
        ->with(true, Mockery::type(Router::class))
        ->andReturn(false);

    $router = new Router;
    $router->register();
    $this->assertSame(Filters\applied('fastendpoints_is_to_register'), 1);
    $this->assertSame(Actions\did('fastendpoints_before_register'), 0);
    $this->assertSame(Actions\did('fastendpoints_after_register'), 0);
    $this->assertFalse(has_action('rest_api_init', [$router, 'registerEndpoints']));
})->group('router', 'register');

test('Register router with invalid base namespace', function () {
    Functions\when('esc_html__')->returnArg();
    Functions\when('wp_die')->alias(function ($msg) {
        throw new Exception($msg);
    });
    $router = new Router('');
    expect(function () use ($router) {
        $router->register();
    })->toThrow(Exception::class, 'No api namespace specified in the parent router');

    $this->assertSame(Filters\applied('fastendpoints_is_to_register'), 1);
    $this->assertSame(Actions\did('fastendpoints_before_register'), 0);
    $this->assertSame(Actions\did('fastendpoints_after_register'), 0);
    $this->assertFalse(has_action('rest_api_init', [$router, 'registerEndpoints']));
})->group('router', 'register');

test('Register router with invalid version', function () {
    Functions\when('esc_html__')->returnArg();
    Functions\when('wp_die')->alias(function ($msg) {
        throw new Exception($msg);
    });
    $router = new Router;
    expect(function () use ($router) {
        $router->register();
    })->toThrow(Exception::class, 'No api version specified in the parent router');

    $this->assertSame(Filters\applied('fastendpoints_is_to_register'), 1);
    $this->assertSame(Actions\did('fastendpoints_before_register'), 0);
    $this->assertSame(Actions\did('fastendpoints_after_register'), 0);
    $this->assertFalse(has_action('rest_api_init', [$router, 'registerEndpoints']));
})->group('router', 'register');

test('Trying to register a sub-router first', function () {
    Functions\when('esc_html__')->returnArg();
    Functions\when('wp_die')->alias(function ($msg) {
        throw new Exception($msg);
    });
    $router = new Router('api', 'v1');
    $subRouter = new Router('sub-api');
    $router->includeRouter($subRouter);
    expect(function () use ($subRouter) {
        $subRouter->register();
    })->toThrow(Exception::class, 'You are trying to build a sub-router before building the parent router. \
					Call the build() function on the parent router only!');

    $this->assertSame(Filters\applied('fastendpoints_is_to_register'), 1);
    $this->assertSame(Actions\did('fastendpoints_before_register'), 0);
    $this->assertSame(Actions\did('fastendpoints_after_register'), 0);
    $this->assertFalse(has_action('rest_api_init', [$router, 'registerEndpoints']));
})->group('router', 'register');

test('Register single router', function () {
    Actions\expectAdded('rest_api_init')
        ->with('Wp\FastEndpoints\Router->registerEndpoints()')
        ->times(1);
    $router = new Router('api', 'v1');
    $router->register();

    $this->assertSame(Filters\applied('fastendpoints_is_to_register'), 1);
    $this->assertSame(Actions\did('fastendpoints_before_register'), 1);
    $this->assertSame(Actions\did('fastendpoints_after_register'), 1);
})->group('router', 'register');

test('Register router with sub-routers mocks', function () {
    Actions\expectAdded('rest_api_init')
        ->with('Wp\FastEndpoints\Router->registerEndpoints()')
        ->times(1);
    $router = new Router('api', 'v1');

    $returnNull = fn () => null;
    $permissionCallable = fn () => true;
    $router->inject('test', $returnNull);
    $router->permission($permissionCallable);

    $subRouter1 = Mockery::mock(Router::class);
    $subRouter1->expects()->inject('test', $returnNull);
    $subRouter1->expects()->setInheritPermissionHandlers([$permissionCallable]);
    $subRouter1->expects()->register();

    $subRouter2 = Mockery::mock(Router::class);
    $subRouter2->expects()->inject('test', $returnNull);
    $subRouter2->expects()->setInheritPermissionHandlers([$permissionCallable]);
    $subRouter2->expects()->register();

    Helpers::setNonPublicClassProperty($router, 'subRouters', [$subRouter1, $subRouter2]);
    $router->register();

    $this->assertSame(Filters\applied('fastendpoints_is_to_register'), 1);
    $this->assertSame(Actions\did('fastendpoints_before_register'), 1);
    $this->assertSame(Actions\did('fastendpoints_after_register'), 1);
})->group('router', 'register');

test('Register router with sub-routers', function () {
    Functions\when('esc_html__')->returnArg();
    Functions\when('wp_die')->alias(function ($msg) {
        throw new Exception($msg);
    });
    Actions\expectAdded('rest_api_init')
        ->with('Wp\FastEndpoints\Router->registerEndpoints()')
        ->times(3);
    $router = new Router('api', 'v1');
    $firstSubRouter = new Router('first');
    $secondSubRouter = new Router('second');
    $router->includeRouter($firstSubRouter);
    $router->includeRouter($secondSubRouter);
    $router->register();

    $this->assertSame(Filters\applied('fastendpoints_is_to_register'), 3);
    $this->assertSame(Actions\did('fastendpoints_before_register'), 1);
    $this->assertSame(Actions\did('fastendpoints_after_register'), 1);
})->group('router', 'register');

test('Register routers with dependencies', function () {
    Functions\when('esc_html__')->returnArg();

    $router = new Router('api', 'v1');
    $router->depends(['api-plugin']);

    $subNoDependsRouter = new Router('sub-no-dependencies');

    $subRouter = new Router('sub');
    $subRouter->depends('sub-plugin');

    $childSubRouter = new Router('child');
    $childSubRouter->depends(['child-plugin', 'child-2-plugin']);

    $router->includeRouter($subNoDependsRouter);
    $subRouter->includeRouter($childSubRouter);
    $router->includeRouter($subRouter);

    $router->register();

    expect(Helpers::getNonPublicClassProperty($router, 'plugins'))
        ->toBe(['api-plugin'])
        ->and(Helpers::getNonPublicClassProperty($subNoDependsRouter, 'plugins'))
        ->toBe(['api-plugin'])
        ->and(Helpers::getNonPublicClassProperty($subRouter, 'plugins'))
        ->toBe(['sub-plugin', 'api-plugin'])
        ->and(Helpers::getNonPublicClassProperty($childSubRouter, 'plugins'))
        ->toBe(['child-plugin', 'child-2-plugin', 'sub-plugin', 'api-plugin']);
})->group('router', 'register');

// depends

test('Specifying router dependencies', function (array|string $dependencies) {
    $router = new Router('api', 'v1');
    $router->depends($dependencies);
    $dependencies = is_string($dependencies) ? [$dependencies] : $dependencies;
    $plugins = Helpers::getNonPublicClassProperty($router, 'plugins');
    expect($plugins)
        ->toBeArray()
        ->toBe($dependencies);
})->with([
    'plugin1',
    [['plugin1', 'plugin2']],
])->group('router', 'depends');

test('Specifying router dependencies multiple times', function (string $firstDependency, string $secondDependency) {
    $router = new Router('api', 'v1');
    $router->depends($firstDependency);
    $plugins = Helpers::getNonPublicClassProperty($router, 'plugins');
    expect($plugins)
        ->toBeArray()
        ->toBe([$firstDependency]);
    $router->depends($secondDependency);
    $plugins = Helpers::getNonPublicClassProperty($router, 'plugins');
    expect($plugins)
        ->toBeArray()
        ->toBe([$firstDependency, $secondDependency]);
})->with([['plugin1', 'plugin2']])->group('router', 'depends');

// permission

test('Specifying router permission callable', function () {
    $router = new Router('api', 'v1');
    $permissionCallable = fn () => true;
    $router->permission($permissionCallable);
    $permissionHandlers = Helpers::getNonPublicClassProperty($router, 'permissionHandlers');
    expect($permissionHandlers)
        ->toHaveCount(1)
        ->and($permissionHandlers[0])
        ->toBe($permissionCallable);
})->group('router', 'permission');

test('Router permission callbacks preserve registration order', function () {
    $router = new Router('api', 'v1');
    $permissionCallable = fn () => true;
    $secondPermissionCallable = fn () => true;
    $router->permission($permissionCallable);
    $router->permission($secondPermissionCallable);
    $permissionHandlers = Helpers::getNonPublicClassProperty($router, 'permissionHandlers');
    expect($permissionHandlers)
        ->toHaveCount(2)
        ->and($permissionHandlers[0])
        ->toBe($permissionCallable)
        ->and($permissionHandlers[1])
        ->toBe($secondPermissionCallable);
})->group('router', 'permission');

test('Router permission callbacks are inherited by sub-routers before endpoint callbacks', function () {
    Functions\when('esc_html__')->returnArg();
    Functions\when('register_rest_route')->justReturn(true);

    $router = new Router('api', 'v1');
    $parentPermissionCallable = fn () => true;
    $childPermissionCallable = fn () => true;
    $endpointPermissionCallable = fn () => true;
    $router->permission($parentPermissionCallable);

    $subRouter = new Router('sub');
    $subRouter->permission($childPermissionCallable);
    $endpoint = $subRouter
        ->get('test', '__return_true')
        ->permission($endpointPermissionCallable);

    $router->includeRouter($subRouter);
    $router->register();
    $subRouter->registerEndpoints();

    expect(Helpers::getNonPublicClassProperty($subRouter, 'permissionHandlers'))
        ->toBe([$childPermissionCallable])
        ->and(Helpers::getNonPublicClassProperty($subRouter, 'inheritedPermissionHandlers'))
        ->toBe([$parentPermissionCallable])
        ->and(Helpers::getNonPublicClassProperty($endpoint, 'permissionHandlers'))
        ->toBe([$endpointPermissionCallable])
        ->and(Helpers::getNonPublicClassProperty($endpoint, 'inheritedPermissionHandlers'))
        ->toBe([$parentPermissionCallable, $childPermissionCallable]);
})->group('router', 'permission');

test('Router permission callbacks are not duplicated when registering endpoints more than once', function () {
    Functions\when('register_rest_route')->justReturn(true);

    $router = new Router('api', 'v1');
    $permissionCallable = fn () => true;
    $endpointPermissionCallable = fn () => true;
    $endpoint = $router
        ->get('test', '__return_true')
        ->permission($endpointPermissionCallable);
    $router->permission($permissionCallable);

    $router->registerEndpoints();
    $router->registerEndpoints();

    expect(Helpers::getNonPublicClassProperty($endpoint, 'inheritedPermissionHandlers'))
        ->toBe([$permissionCallable])
        ->and(Helpers::getNonPublicClassProperty($endpoint, 'permissionHandlers'))
        ->toBe([$endpointPermissionCallable]);
})->group('router', 'permission');

test('Router permissions are propagated through the router contract', function () {
    Actions\expectAdded('rest_api_init')
        ->with('Wp\FastEndpoints\Router->registerEndpoints()')
        ->times(1);

    $permissionCallable = fn () => true;
    $router = new Router('api', 'v1');
    $router->permission($permissionCallable);

    $subRouter = Mockery::mock(RouterContract::class);
    $subRouter->expects()->setInheritPermissionHandlers([$permissionCallable]);
    $subRouter->shouldReceive('register')->once();
    $subRouter->shouldReceive('depends')->never();
    $subRouter->shouldReceive('inject')->never();

    Helpers::setNonPublicClassProperty($router, 'subRouters', [$subRouter]);
    $router->register();

    expect(true)->toBeTrue();
})->group('router', 'permission');

// Inject

test('Inject', function () {
    $router = new Router('api', 'v1');

    $returnNull = fn () => null;
    $router->inject('test', $returnNull);
    $router->inject('test', fn () => false);

    $router->inject('test-2', fn () => false);
    $router->inject('test-2', $returnNull, override: true);

    expect(Helpers::getNonPublicClassProperty($router, 'definitions'))
        ->toBe([
            'test' => $returnNull,
            'test-2' => $returnNull,
        ]);
})->group('router', 'inject');

test('Inject with sub-routers', function () {
    $router = new Router('api', 'v1');

    $returnNull = fn () => null;
    $router->inject('test', $returnNull);

    $subRouter = Mockery::mock(Router::class);
    $subRouter->shouldReceive('inject')->withArgs(['test', $returnNull]);
    $subRouter->expects()->register();

    Helpers::setNonPublicClassProperty($router, 'subRouters', [$subRouter]);
    $router->register();

    expect(Helpers::getNonPublicClassProperty($router, 'definitions'))
        ->toBe(['test' => $returnNull]);
})->group('router', 'inject');

// OpenAPI

test('OpenAPI spec endpoint is hidden from the REST API index', function () {
    $registered = [];
    Functions\when('register_rest_route')->alias(function ($namespace, $route, $args) use (&$registered): bool {
        $registered[$route] = $args;

        return true;
    });

    $router = new Router('api', 'v1');
    $router->get('ping', '__return_true');
    $router->openapi();
    $router->registerEndpoints();

    expect($registered['/openapi.json']['show_in_index'])
        ->toBeFalse()
        ->and($registered['/ping'])
        ->not->toHaveKey('show_in_index');
})->group('router', 'openapi');
