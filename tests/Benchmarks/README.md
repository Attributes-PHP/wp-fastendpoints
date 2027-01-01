# Framework benchmarks

Run the suite with PHP 8.3+ and the Composer development dependencies installed:

```bash
composer install
composer benchmark
```

Run one subject with:

```bash
vendor/bin/phpbench run --filter=benchOpenApiGeneration --report=aggregate
```

`bootstrap.php` provides deterministic WordPress request, response, hook, capability, and route-registration mocks. No WordPress installation or database is needed. PHPBench uses its remote executor so every iteration runs in a fresh PHP process.

The suite covers empty and scalar endpoint dispatch, model hydration with response filtering, permission callbacks, a ten-model response collection, ten-endpoint router registration, and OpenAPI generation.

## Baseline and proposed changes

The baseline is commit `54d8a22` (`main`). Measurements used PHP 8.4.29 on an Intel Xeon Platinum 8581C, with Xdebug and OPcache disabled. Each value below is the median of three alternating baseline/optimized runs, with five PHPBench iterations per run. Times are microseconds per operation; lower is better. These shared-sandbox results are directional rather than universal limits.

| Subject | Baseline | Optimized | Change |
| --- | ---: | ---: | ---: |
| Empty endpoint | 1.770 μs | 1.766 μs | -0.2% |
| Scalar endpoint | 13.909 μs | 13.946 μs | +0.3% |
| Model endpoint | 40.912 μs | 41.262 μs | +0.9% |
| Permission callback | 4.928 μs | 4.819 μs | -2.2% |
| Ten-model response collection | 78.726 μs | 77.082 μs | -2.1% |
| Ten-endpoint router registration | 4.503 μs | 4.075 μs | **-9.5%** |
| OpenAPI generation | 14.533 μs | 12.990 μs | **-10.6%** |

The changes target the two repeatable wins:

- `Router::registerEndpoints()` resolves inherited permission handlers once per router instead of once per endpoint.
- OpenAPI generation reuses class and property reflection, avoids instantiating metadata that cannot affect a schema, and reflects closures directly.

The ten-model response collection remains the largest measured cost, dominated by Strictify hydration and serialization. Response validation semantics are left unchanged. A zero-argument dispatch fast path and request-payload caching were also benchmarked, but not included: process-isolated comparisons did not show a consistent win and showed overhead for single-parameter handlers.
