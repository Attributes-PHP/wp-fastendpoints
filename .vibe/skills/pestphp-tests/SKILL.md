---
name: pestphp-tests
description: Write or review PestPHP tests in this repository. Load when adding tests, refactoring test structure, or when test code feels hard to review. The goal is tests that are easy and fast to review: short, self-contained bodies with inline models, dataset-driven inputs via ->with(), a single source of truth between the thing under test and its expected behavior, and helpers only when they make review easier rather than hiding the logic under test.
---

# PestPHP tests

The goal of this skill is to create tests that are easy and fast to review.
The perfect test is short and contains all the context the reviewer needs —
no constant scrolling up and down, no shifting between files to chase helper
logic. Perfection is not always possible, but it is the end goal: strive for
tests that are easy to review.

This does **not** mean helpers are banned. A helper earns its place when it
makes the test easier to review: short, obvious at a glance, and extracting
logic that is not relevant to what the test verifies. `constraintAndSchema()`
is the model example — a few lines of reflection boilerplate that keep every
test body focused on the actual assertion. Judge every helper by one
question: does reading this test require opening that helper, and is what's
inside worth the trip?

## Project conventions

- Unit tests live in `tests/Unit/`, mirroring the `src/` namespace:
  `Attributes\Wp\FastEndpoints\Tests\Unit\...`
- File header: `/** ... @license MIT */`, then `declare(strict_types=1);`
- Import global functions explicitly: `use function preg_match;` etc.
- WordPress function mocking uses Brain Monkey:

  ```php
  beforeEach(function () { Monkey\setUp(); });
  afterEach(function () { Monkey\tearDown(); });
  ```

  (The base `Tests\TestCase` already does this for class-based tests; Pest file
  tests need the explicit hooks.)
- Add `mutates(ClassUnderTest::class);` for classes the mutation suite targets.
- Tag tests with `->group('openapi', 'schema', ...)` matching existing groups.
- Run: `composer run-script test:unit` (optionally filter a file path), lint with
  `composer run-script test:lint` (mago format). Always run both before committing.

## Core principles

### 1. Self-contained tests: inline models, no shared fixtures

Each test declares its own minimal input — typically an anonymous class with a
single property — directly in the test body. Never build a giant shared fixture
class with dozens of properties: it couples unrelated tests, and the attribute
under test ends up far away from the code that exercises it.

```php
test('Digit parity', function (string $input) {
    [$constraint, $schema] = constraintAndSchema(new class extends BaseModel {
        #[Digit]
        public string $value;
    });
    // ...
});
```

### 2. Single source of truth

When a test compares two sides (e.g. generated schema vs runtime validation),
derive **both** from the same declaration. A tiny helper that reflects on the
inline model and returns both sides makes drift impossible by construction:

```php
/**
 * @return array{0: object, 1: array}
 */
function constraintAndSchema(BaseModel $model): array
{
    $property = new ReflectionProperty($model, 'value');
    $attributes = $property->getAttributes();

    return [
        $attributes[0]->newInstance(),
        (new SchemaGenerator)->forType($property->getType(), $attributes),
    ];
}
```

Do not create the two sides independently (`new Digit()` in one place,
`#[Digit]` in a fixture elsewhere) — they will drift apart silently.

### 3. Extract boilerplate, never logic

Apply the prime directive: a helper is good when reviewing it is trivial and
the test body stays focused on the verification. Small helpers that remove
repetitive setup (reflection, object construction) pass that bar. Helpers
that encapsulate the **verification logic** fail it: they force the reviewer
to trust code they cannot see, and reviewing them means leaving the test.

- Good: `constraintAndSchema()` — pure setup, same in every test, obvious
  at a glance.
- Bad: `openApiPasses($schema, $value)` — a generic evaluator handling every
  keyword. Each test must instead inline the evaluation for the specific
  keywords its schema uses:

  ```php
  // pattern-based constraint:
  $openApiResult = preg_match('~'.$schema['pattern'].'~', $input) === 1;

  // numeric bound:
  $openApiResult = $input >= $schema['minimum'];

  // enum:
  $openApiResult = in_array($input, $schema['enum'], true);
  ```

  The reviewer sees exactly which keywords are checked and how.

### 4. Read expectations from the artifact, never hardcode them

The point of a parity test is that the **generated** artifact drives the
expectation. Read values from the generated schema (`$schema['pattern']`,
`$schema['minimum']`, `$schema['allOf'][0]['contains']['const']`, ...) instead
of repeating literals. If generation changes, the test follows — and breaks
only when generation and runtime genuinely disagree.

The general rule behind this: expectations should come from the code under
test, not from assumptions copied into the test. A literal repeated in the
test can only catch regressions against itself.

### 5. Dataset-driven inputs with `->with()`

One test per input, named by the dataset value:

```php
})->with(['abc123', '', 'a b', 'é'])
  ->group('openapi', 'schema', 'constraints', 'parity');
```

Cover both sides: valid inputs, invalid inputs, and boundary values (empty
string, min/max edges, case variations). Named keys make failure output
self-explanatory:

```php
->with([
    'empty cart' => [[], 0.0],
    'single item' => [[12.50], 12.50],
])
```

**Array inputs need double wrapping** so Pest passes the array as one argument
instead of spreading it:

```php
->with([[['x']], [['x', 'y']], [[]]])   // each entry: [ <the array input> ]
```

A single-input test needs no dataset — don't wrap one value in `->with()`
just for uniformity.

### 6. Name tests for the reviewer

The test name is the first thing read in a failure report. State the
behavior: `standard discount exports 10% off` beats `test discounts`.
Dataset keys add the input context, so a failure reads like a bug report:
`standard discount exports 10% off with ('empty cart')`.

## Examples

### Plain test: no helpers needed

Not every test compares two sides. When the body is already short and
complete, add nothing — no fixture, no helper, no abstraction:

```php
test('order total sums item prices', function (array $prices, float $expected) {
    $order = new Order(array_map(fn (float $p) => new Item($p), $prices));

    expect($order->total())->toBe($expected);
})->with([
    'empty cart' => [[], 0.0],
    'single item' => [[12.50], 12.50],
    'multiple items' => [[10.0, 20.0, 5.5], 35.5],
]);
```

Arrange, act, assert — all visible in three lines. This is the minimal end
of the spectrum; the principles below scale up from here only when needed.

### Before / after: refactoring for reviewability

Generic example (not from this repo): a shop applies discount rules at
runtime and exports the same rules as JSON for the storefront. Tests verify
the exported JSON matches the runtime behavior.

**Before — hard to review:**

```php
class DiscountFixture extends BaseModel
{
    #[PercentOff(10)] public float $standard;
    #[PercentOff(20)] public float $vip;
    #[PercentOff(30)] public float $bulk;
    // ... 12 more rules
}

function jsonApplies(array $schema, float $total): bool
{
    // 60 lines handling every keyword: percentOff, minTotal, enum, pattern...
}

test('discount rules', function () {
    assertRules('standard', [50.0, 100.0, 200.0]);
    assertRules('vip', [50.0, 100.0, 200.0]);
});
```

Why it fails the prime directive:

- The rule under test lives in a shared fixture, far from the assertion.
- `jsonApplies()` hides the evaluation — reviewing it means leaving the test
  and holding 60 lines of generic keyword handling in your head.
- `assertRules()` hides both the inputs and the assertion; one test covers
  several unrelated rules, so a failure doesn't say which rule broke.

**After — easy to review:**

```php
test('standard discount exports 10% off', function (float $total) {
    [$rule, $schema] = ruleAndSchema(new class extends BaseModel {
        #[PercentOff(10)]
        public float $value;
    });

    $jsonResult = $total * (1 - $schema['percentOff'] / 100);

    expect($rule->apply($total))->toBe($jsonResult);
})->with([50.0, 100.0, 200.0]);
```

Every principle is visible in a few lines: the rule is declared inline
(principle 1), `ruleAndSchema()` is the same five-line setup helper as
`constraintAndSchema()` above, deriving both sides from one attribute
(principle 2), the evaluation is inline and reads the expectation from the
exported JSON (principles 3 and 4), and each input is its own named test
(principles 5 and 6).

## Review checklist

Before submitting a test, verify:

- [ ] The body shows **what** is verified, not just **that** something is
- [ ] Every helper is short enough to review at a glance — or inline it
- [ ] Inputs cover valid, invalid, and boundary values
- [ ] Expectations derive from the code under test, not copied literals
- [ ] The test name states the behavior, so a failure reads like a bug report
- [ ] No shared fixture or state couples this test to unrelated tests

## Gotchas

### General

- **Shared state**: avoid static properties or singletons that leak between
  tests; `beforeEach` runs per test for a reason.
- **Time and randomness**: inject or mock clocks and random sources instead
  of calling `now()` or `rand()` inside assertions.

### Parity-specific

- **`preg_match` delimiters**: generated patterns may contain `~` or `#`.
  Use `~` when the pattern allows it; otherwise escape
  (`str_replace('~', '\~', $pattern)`) with a comment explaining why.
- **Engine semantics**: constraints validated with PCRE internally inherit
  PCRE quirks (e.g. `$` matching before a trailing newline) that ECMA-262
  OpenAPI validators do not share. Avoid dataset inputs that depend on these
  differences (trailing newlines, multibyte strings vs `strlen`), and document
  intentional gaps (e.g. calendar validity enforced at runtime only) in a
  comment near the dataset.
- **Misconfigured constraints**: some constructor arguments can never satisfy
  the runtime validation (e.g. an Email domain without a dot). Exclude those
  inputs and say why in a comment rather than encoding the mismatch.

## Parity test template

For tests comparing a generated artifact against runtime behavior:

```php
test('Something parity', function (string $input) {
    [$constraint, $schema] = constraintAndSchema(new class extends BaseModel {
        #[SomeConstraint(option: 'x')]
        public string $value;
    });

    // Inline evaluation of exactly the keywords this schema uses.
    $openApiResult = preg_match('~'.$schema['pattern'].'~', $input) === 1;

    expect($constraint->validate($input))->toBe($openApiResult);
})->with([/* valid, invalid, boundary inputs */])
    ->group('openapi', 'schema', 'constraints', 'parity');
```

Reference implementation: `tests/Unit/OpenApi/ConstraintParityTest.php`.
