# AGENTS.md

Guidance for LLM agents working in this repository.

## Project Overview

**WP-FastEndpoints** is a PHP library for building WordPress REST API endpoints using PHP attributes. It emphasizes simplicity, type safety, and readability. Endpoints are declared with type-hinted parameters that are automatically validated, and responses can be filtered through declared schemas.

- **Package**: `attributes-php/wp-fastendpoints`
- **Namespace**: `Attributes\Wp\FastEndpoints\`
- **PHP**: ^8.3
- **WordPress**: 6.x
- **License**: MIT

## Repository Layout

```
src/                  Library source code
  ├── Endpoint.php    Core endpoint registration and dispatch logic
  ├── Router.php      Groups endpoints under a shared namespace/base
  ├── Options/        Request parameter attributes (Query, Body, Header, etc.)
  ├── Middlewares/    Request/response middleware (e.g. ResponseMiddleware)
  ├── OpenApi/        OpenAPI specification generation
  ├── DI/             Dependency injection support (LazyLoadParameters)
  └── Helpers/        Utility classes (WpError)

tests/
  ├── Unit/           Pest unit tests (no WordPress runtime)
  ├── Integration/    Tests running inside wp-env WordPress instance
  ├── Endtoend/       E2E tests with activated plugin in wp-env
  ├── Benchmarks/     PHPBench benchmarks
  ├── Models/         Test fixture classes
  ├── Pest.php        Pest configuration (groups, base TestCase)
  ├── TestCase.php    Base unit test case
  ├── constants.php   Test constants (autoloaded)
  └── wp-overrides.php WordPress function mocks (autoloaded)

docs/                 Documentation site (Zensical/MkDocs)
fastendpoints.php     Plugin bootstrap for E2E tests (not for production)
```

## Tech Stack

| Tool | Purpose | Config |
|------|---------|--------|
| [Pest](https://pestphp.com) v4 | Test framework (Unit, Integration, E2E) | `phpunit.xml`, `tests/Pest.php` |
| [Mago](https://github.com/carthage-software/mago) | Formatter & linter (Laravel preset) | `mago.toml` |
| [PHPBench](https://phpbench.github.io) | Benchmarking | `phpbench.json` |
| [wp-env](https://github.com/WordPress/env) | WordPress environment for Integration/E2E tests | `.wp-env.test.json`, `package.json` |
| [Strictify](https://github.com/Attributes-PHP/strictify) | Type-hint validation & DI | composer dependency |

## Build & Test Commands

```bash
# Install dependencies
composer update --prefer-stable --no-interaction
npm install

# Lint / format
composer lint            # Format code with Mago
composer test:lint       # Check formatting (CI mode)

# Unit tests (fast, no WordPress needed)
composer test:unit

# Integration tests (requires Docker + wp-env)
composer test:integration

# End-to-end tests (requires Docker + wp-env)
composer test:endtoend

# Full suite (lint + unit + integration + e2e)
composer test

# Coverage
composer test:coverage

# Mutation testing
composer test:mutate

# Benchmarks
composer benchmark
```

### Running a single test

```bash
# Unit test by file
php -d error_reporting=24575 vendor/bin/pest tests/Unit/RouterTest.php

# Unit test by filter
php -d error_reporting=24575 vendor/bin/pest --filter=testName
```

## Code Style

- **Strict types**: All PHP files use `declare(strict_types=1);`
- **Formatter**: Mago with the `laravel` preset. Run `composer lint` before committing.
- **No comments policy**: Do not add code comments unless explicitly requested. The codebase uses descriptive naming and DocBlocks on public API methods only.
- **Imports**: Function imports via `use function` are used extensively (e.g. `use function apply_filters;`).
- **Namespace**: `Attributes\Wp\FastEndpoints\` maps to `src/` via PSR-4.

## Testing Guidelines

- **Unit tests** (`tests/Unit/`): Use `Attributes\Wp\FastEndpoints\Tests\TestCase` as base. WordPress functions are mocked via [Brain Monkey](https://github.com/brain/monkey) in `tests/wp-overrides.php`. These run without a WordPress instance.
- **Integration tests** (`tests/Integration/`): Run inside a real WordPress via wp-env. Tagged with `->group('integration')`.
- **E2E tests** (`tests/Endtoend/`): Run inside WordPress with the `fastendpoints.php` plugin activated. Tagged with `->group('endtoend')`.
- **Pest groups** are configured in `tests/Pest.php`.
- When adding new features, add or update unit tests at minimum. Integration/E2E tests are needed when WordPress runtime behavior is involved.

## Key Architectural Concepts

1. **Router** (`src/Router.php`): Entry point. Groups endpoints under a namespace (e.g. `my-api/v1`). Supports sub-routers via `includeRouter()`, dependency injection via `inject()`, and shared permission callbacks via `permission()`.

2. **Endpoint** (`src/Endpoint.php`): Represents a single REST route. Created via `Router::get()`, `::post()`, etc. Supports:
   - `hasCap()` — WordPress capability checks
   - `returns()` — Response schema filtering via `ResponseMiddleware`
   - `middleware()` — Custom middleware
   - `permission()` — Custom permission callbacks
   - `depends()` — Plugin dependency declarations

3. **Options** (`src/Options/`): PHP attributes for request parameters (`#[Query]`, `#[Body]`, `#[Header]`, `#[Cookie]`, `#[Url]`, `#[File]`, `#[Json]`, `#[Any]`). Values are validated and injected via Strictify.

4. **OpenAPI** (`src/OpenApi/`): Generates OpenAPI specs from endpoint declarations. Enabled via `Router::openapi()`.

5. **Dependency Injection**: Handlers receive dependencies (`$endpoint`, `$request`, `$response`) by parameter name. Custom dependencies are registered via `Router::inject()` and consumed with `#[Depends]`.

## CI Pipeline

GitHub Actions (`.github/workflows/tests.yml`) runs on PHP 8.3 against WordPress 6.0.18, 6.9.11, and 7.1.4:

1. `composer test` — lint, unit, integration, E2E
2. `composer test:mutate` — mutation testing

Coverage is uploaded to Codecov via `.github/workflows/badges.yml`.

## When Making Changes

1. Run `composer lint` to format code.
2. Run `composer test:unit` for fast feedback.
3. If WordPress runtime behavior changed, run `composer test:integration` and `composer test:endtoend` (requires Docker).
4. Ensure `composer test:lint` passes (CI enforces formatting).
