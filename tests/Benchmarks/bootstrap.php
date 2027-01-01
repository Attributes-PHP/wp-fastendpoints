<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

if (! class_exists('WP_REST_Request')) {
    class WP_REST_Request
    {
        public function __construct(
            private array $urlParams = [],
            private array $queryParams = [],
            private array $jsonParams = [],
            private array $bodyParams = [],
            private array $headers = [],
            private array $fileParams = [],
            private bool $jsonContentType = true,
        ) {}

        public function get_url_params(): array
        {
            return $this->urlParams;
        }

        public function get_query_params(): array
        {
            return $this->queryParams;
        }

        public function get_json_params(): array
        {
            return $this->jsonParams;
        }

        public function get_body_params(): array
        {
            return $this->bodyParams;
        }

        public function get_file_params(): array
        {
            return $this->fileParams;
        }

        public function get_params(): array
        {
            return $this->urlParams + $this->queryParams + $this->jsonParams + $this->bodyParams;
        }

        public function get_header(string $name): string
        {
            return $this->headers[$name] ?? '';
        }

        public function has_param(string $name): bool
        {
            return array_key_exists($name, $this->get_params());
        }

        public function get_param(string $name): mixed
        {
            return $this->get_params()[$name] ?? null;
        }

        public function is_json_content_type(): bool
        {
            return $this->jsonContentType;
        }
    }
}

if (! function_exists('apply_filters')) {
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
    {
        return $value;
    }
}

if (! function_exists('is_wp_error')) {
    function is_wp_error(mixed $value): bool
    {
        return $value instanceof WP_Error;
    }
}

if (! function_exists('__')) {
    function __(string $message): string
    {
        return $message;
    }
}

if (! function_exists('esc_html__')) {
    function esc_html__(string $message): string
    {
        return $message;
    }
}

if (! function_exists('register_rest_route')) {
    function register_rest_route(string $namespace, string $route, array $args, bool $override = false): bool
    {
        return true;
    }
}

if (! function_exists('add_action')) {
    function add_action(string $hook, callable $callback): bool
    {
        return true;
    }
}

if (! function_exists('do_action')) {
    function do_action(string $hook, mixed ...$args): void {}
}

if (! function_exists('has_action')) {
    function has_action(string $hook, callable $callback): bool
    {
        return true;
    }
}

if (! function_exists('current_user_can')) {
    function current_user_can(string $capability, mixed ...$args): bool
    {
        return true;
    }
}

if (! function_exists('get_bloginfo')) {
    function get_bloginfo(string $show): string
    {
        return 'Benchmark';
    }
}

if (! function_exists('wp_die')) {
    function wp_die(string $message): never
    {
        throw new RuntimeException($message);
    }
}

if (! function_exists('__return_true')) {
    function __return_true(): bool
    {
        return true;
    }
}
