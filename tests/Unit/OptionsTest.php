<?php

/**
 * Holds tests for all options classes.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Tests\Unit\Schemas;

use Attributes\Strictify\Exceptions\NotFoundException;
use Attributes\Wp\FastEndpoints\Options\Any;
use Attributes\Wp\FastEndpoints\Options\BaseOption;
use Attributes\Wp\FastEndpoints\Options\Body;
use Attributes\Wp\FastEndpoints\Options\Cookie;
use Attributes\Wp\FastEndpoints\Options\File;
use Attributes\Wp\FastEndpoints\Options\Header;
use Attributes\Wp\FastEndpoints\Options\Json;
use Attributes\Wp\FastEndpoints\Options\Query;
use Attributes\Wp\FastEndpoints\Options\Url;
use Mockery;
use WP_REST_Request;

// Options

mutates(
    Any::class,
    BaseOption::class,
    Body::class,
    Cookie::class,
    File::class,
    Header::class,
    Json::class,
    Query::class,
    Url::class,
);

test('Resolves the query parameter of the field name', function () {
    $option = new Query;
    $option->setFieldName('post_id');
    $request = Mockery::mock(WP_REST_Request::class);
    $request->allows('get_query_params')->andReturn(['post_id' => 10]);

    expect($option->resolve($request))->toBe(10);
})->group('options');

test('Resolves the url parameter of the field name', function () {
    $option = new Url;
    $option->setFieldName('post_id');
    $request = Mockery::mock(WP_REST_Request::class);
    $request->allows('get_url_params')->andReturn(['post_id' => 10]);

    expect($option->resolve($request))->toBe(10);
})->group('options');

test('Resolves the whole json payload when no name is given', function () {
    $option = new Json;
    $option->setFieldName('post_id');
    $request = Mockery::mock(WP_REST_Request::class);
    $request->allows('get_json_params')->andReturn(['post_id' => 10, 'title' => 'Hello']);

    expect($option->resolve($request))->toBe(['post_id' => 10, 'title' => 'Hello']);
})->group('options');

test('Resolves the json entry the name declares', function () {
    $option = new Json('post_id');
    $option->setFieldName('id');
    $request = Mockery::mock(WP_REST_Request::class);
    $request->allows('get_json_params')->andReturn(['post_id' => 10]);

    expect($option->resolve($request))->toBe(10);
})->group('options');

test('Resolves the whole body payload when no name is given', function () {
    $option = new Body;
    $option->setFieldName('post_id');
    $request = Mockery::mock(WP_REST_Request::class);
    $request->allows('get_body_params')->andReturn(['post_id' => 10, 'title' => 'Hello']);

    expect($option->resolve($request))->toBe(['post_id' => 10, 'title' => 'Hello']);
})->group('options');

test('Resolves the body entry the name declares', function () {
    $option = new Body('post_id');
    $option->setFieldName('id');
    $request = Mockery::mock(WP_REST_Request::class);
    $request->allows('get_body_params')->andReturn(['post_id' => 10]);

    expect($option->resolve($request))->toBe(10);
})->group('options');

test('Resolves the header of the field name', function () {
    $option = new Header;
    $option->setFieldName('post_id');
    $request = Mockery::mock(WP_REST_Request::class);
    $request->allows('get_header')->with('post_id')->andReturn('10');

    expect($option->resolve($request))->toBe('10');
})->group('options');

test('Resolves the cookie of the field name', function () {
    $_COOKIE['post_id'] = '10';
    $option = new Cookie;
    $option->setFieldName('post_id');

    expect($option->resolve(Mockery::mock(WP_REST_Request::class)))->toBe('10');
})->group('options');

test('Resolves the file of the field name', function () {
    $option = new File;
    $option->setFieldName('my_file');
    $request = Mockery::mock(WP_REST_Request::class);
    $request->allows('get_file_params')->andReturn(['my_file' => ['full_path' => 'hello-world.txt']]);

    expect($option->resolve($request))->toBe(['full_path' => 'hello-world.txt']);
})->group('options');

test('Resolves the parameter from any source', function () {
    $option = new Any;
    $option->setFieldName('post_id');
    $request = Mockery::mock(WP_REST_Request::class);
    $request->allows('get_params')->andReturn(['post_id' => 10]);

    expect($option->resolve($request))->toBe(10);
})->group('options');

// Name

test('Resolves the header the name declares', function () {
    $option = new Header('x-token');
    $option->setFieldName('token');
    $request = Mockery::mock(WP_REST_Request::class);
    $request->allows('get_header')->with('x-token')->andReturn('secret');

    expect($option->resolve($request))->toBe('secret');
})->group('options');

test('Resolves the query entry the name declares', function () {
    $option = new Query('post_id');
    $option->setFieldName('postId');
    $request = Mockery::mock(WP_REST_Request::class);
    $request->allows('get_query_params')->andReturn(['post_id' => 10]);

    expect($option->resolve($request))->toBe(10);
})->group('options');

test('Throws when the source holds nothing for the field', function (string $optionClass) {
    $option = new $optionClass('missing');
    $option->setFieldName('field');
    $request = Mockery::mock(WP_REST_Request::class);
    $request->allows('get_params')->andReturn([]);
    $request->allows('get_body_params')->andReturn([]);
    $request->allows('get_file_params')->andReturn([]);
    $request->allows('get_header')->andReturn('');
    $request->allows('get_json_params')->andReturn([]);
    $request->allows('get_query_params')->andReturn([]);
    $request->allows('get_url_params')->andReturn([]);

    $cookies = $_COOKIE;
    $_COOKIE = [];

    try {
        expect(fn () => $option->resolve($request))
            ->toThrow(NotFoundException::class, 'No definition for "missing".');
    } finally {
        $_COOKIE = $cookies;
    }
})
    ->with([Any::class, Body::class, Cookie::class, File::class, Header::class, Json::class, Query::class, Url::class])
    ->group('options');
