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
     * The BaseModel class name or instance to be used for validating responses
     */
    protected string|BaseModel $schema;

    /**
     * @param  string|BaseModel  $schema  The BaseModel class name or instance to be used for validating responses
     */
    public function __construct(string|BaseModel $schema)
    {
        if (is_string($schema) && ! is_subclass_of($schema, BaseModel::class)) {
            throw new \InvalidArgumentException('The response schema must be a BaseModel class name or instance.');
        }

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

        try {
            $response->set_data($this->serialize($data));
        } catch (ValidationException $e) {
            $wpError = new WpError(WP_Http::INTERNAL_SERVER_ERROR, 'Invalid response', ['errors' => $e->getErrors()]);

            return apply_filters('fastendpoints_response_error', $wpError, $e, $response, $request, $this);
        }

        return null;
    }

    /**
     * Validates the response data against the schema and serializes it back into
     * an array, using the aliases so that the output round-trips.
     *
     * @param  mixed  $data  Current REST response data.
     */
    protected function serialize(mixed $data): mixed
    {
        if ($data instanceof BaseModel) {
            return $data->toDict(includeSensitive: false, useAlias: true);
        }

        $schema = is_string($this->schema) ? new $this->schema : $this->schema;

        return validate((array) $data, $schema)->toDict(includeSensitive: false, useAlias: true);
    }

    protected function getData(WP_REST_Request $request, WP_REST_Response $response): mixed
    {
        $data = $response->get_data();
        if (is_object($data)) {
            if (method_exists($data, 'to_array')) {
                $data = $data->to_array();
            }
        }

        return apply_filters('fastendpoints_response_data', $data, $response, $request, $this);
    }
}
