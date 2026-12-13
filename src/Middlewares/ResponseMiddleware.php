<?php

/**
 * Holds logic check/parse the REST response of an endpoint. Making sure that the required data is sent
 * back and that no unnecessary fields are retrieved.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Middlewares;

use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Exceptions\ValidationException;
use Attributes\Wp\FastEndpoints\Contracts\Middlewares\Middleware;
use Attributes\Wp\FastEndpoints\Helpers\WpError;
use WP_Error;
use WP_Http;
use WP_REST_Request;
use WP_REST_Response;

use function Attributes\Strictify\validate;

/**
 * ResponseMiddleware class that checks/parses the REST response of an endpoint before sending it to the client.
 *
 * @author André Gil <andre_gil22@hotmail.com>
 */
class ResponseMiddleware extends Middleware
{
    /**
     * The class or instance to be used for validating responses
     */
    protected string|object $schema;

    /**
     * @param  string|object  $schema  The class or instance to be used for validating responses
     */
    public function __construct(string|object $schema)
    {
        parent::__construct();
        $this->schema = $schema;
    }

    /**
     * Ensures that only the necessary properties are retrieved in a response
     *
     * @param  WP_REST_Request  $request  Current REST Request.
     * @param  WP_REST_Response  $response  Current REST response.
     * @return null|WP_Error|WP_REST_Response null if nothing to change, WP_Error on error or WP_REST_Response for early return.
     */
    public function onResponse(WP_REST_Request $request, WP_REST_Response $response): WP_Error|WP_REST_Response|null
    {
        $data = $this->getData($request, $response);
        if (is_wp_error($data) || $data instanceof WP_REST_Response) {
            return $data;
        }

        if (! is_object($data) && ! is_array($data)) {
            return new WpError(
                WP_Http::INTERNAL_SERVER_ERROR,
                'Invalid response data. Expected \'array\' or \'object\' but '.gettype($data).' given.',
            );
        }

        $schemaClass = is_object($this->schema) ? $this->schema::class : $this->schema;

        try {
            $response->set_data($this->serialize($data, $schemaClass));
        } catch (ValidationException $e) {
            $errors = [];
            foreach ($e->getErrors() as $path => $messages) {
                $errors[] = ['field' => $path, 'reason' => implode(', ', $messages)];
            }
            $wpError = new WpError(WP_Http::INTERNAL_SERVER_ERROR, 'Invalid response', ['errors' => $errors]);

            return apply_filters('fastendpoints_response_error', $wpError, $e, $response, $request, $this);
        }

        return null;
    }

    /**
     * Validates the response data against the schema (when it is a BaseModel)
     * and serializes models back to arrays using their aliases.
     */
    protected function serialize(mixed $data, string $schemaClass): mixed
    {
        if ($data instanceof BaseModel) {
            return $data->toDict(useAlias: true, includeNulls: false);
        }

        if (is_array($data) && array_is_list($data)) {
            return array_map(fn (mixed $item): mixed => $this->serialize($item, $schemaClass), $data);
        }

        if (is_subclass_of($schemaClass, BaseModel::class)) {
            $model = validate((array) $data, is_object($this->schema) ? $this->schema : new $schemaClass);

            return $model->toDict(useAlias: true, includeNulls: false);
        }

        return $data;
    }

    protected function getData(WP_REST_Request $request, WP_REST_Response $response): mixed
    {
        $data = $response->get_data();
        if (is_object($data) && method_exists($data, 'to_array')) {
            $data = $data->to_array();
        }

        return apply_filters('fastendpoints_response_data', $data, $response, $request, $this);
    }
}
