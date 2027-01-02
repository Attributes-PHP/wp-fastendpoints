---
title: "Testing"
---

To test our router endpoints we use [Pest PHP](https://pestphp.com/), a testing framework which makes PHP testing
a breeze. If you prefer another testing framework, the same principles apply.

## Testing dependencies

To mock classes and functions we use [Mockery](https://github.com/mockery/mockery).

```bash
composer require mockery/mockery --dev
```

## Testing structure

We are going to write unit and integration tests. Our code structure would look like the following:

```text
my-plugin
│   (...)
│
└───src
│       (...)
│
└───tests
    │   bootstrap.php   # Loads WordPress for integration tests
    │   Helpers.php     # (optional) Helper functions
    │   Pest.php        # Pest configuration file
    │
    └───Integration
    │   │    PostsApiTest.php
    │
    └───Unit
        │    PostsApiTest.php
```
