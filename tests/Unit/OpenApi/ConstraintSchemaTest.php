<?php

/**
 * Holds tests for the constraint mappings of the SchemaGenerator class: every
 * strictify constraint with a faithful OpenAPI expression, and the ones left
 * unmapped because OpenAPI cannot express them. Each test declares its own
 * inline model carrying only the constraints it verifies. Tests for
 * pattern-producing constraints also check the generated pattern against the
 * constraint's own validation, so schema and runtime agree on what they
 * accept.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Tests\Unit\OpenApi;

use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Fields\Constraints\Alnum;
use Attributes\Strictify\Fields\Constraints\Alpha;
use Attributes\Strictify\Fields\Constraints\AlphaDash;
use Attributes\Strictify\Fields\Constraints\Ascii;
use Attributes\Strictify\Fields\Constraints\Base64;
use Attributes\Strictify\Fields\Constraints\Between;
use Attributes\Strictify\Fields\Constraints\Contains;
use Attributes\Strictify\Fields\Constraints\ContainsAny;
use Attributes\Strictify\Fields\Constraints\CreditCard;
use Attributes\Strictify\Fields\Constraints\DateTime;
use Attributes\Strictify\Fields\Constraints\Digit;
use Attributes\Strictify\Fields\Constraints\Domain;
use Attributes\Strictify\Fields\Constraints\Email;
use Attributes\Strictify\Fields\Constraints\EndsWith;
use Attributes\Strictify\Fields\Constraints\Even;
use Attributes\Strictify\Fields\Constraints\HexRgbColor;
use Attributes\Strictify\Fields\Constraints\Iban;
use Attributes\Strictify\Fields\Constraints\In;
use Attributes\Strictify\Fields\Constraints\Ip;
use Attributes\Strictify\Fields\Constraints\Isbn;
use Attributes\Strictify\Fields\Constraints\Json;
use Attributes\Strictify\Fields\Constraints\MacAddress;
use Attributes\Strictify\Fields\Constraints\Max;
use Attributes\Strictify\Fields\Constraints\Min;
use Attributes\Strictify\Fields\Constraints\MultipleOf;
use Attributes\Strictify\Fields\Constraints\Negative;
use Attributes\Strictify\Fields\Constraints\Odd;
use Attributes\Strictify\Fields\Constraints\Positive;
use Attributes\Strictify\Fields\Constraints\PrimeNumber;
use Attributes\Strictify\Fields\Constraints\Regex;
use Attributes\Strictify\Fields\Constraints\Size;
use Attributes\Strictify\Fields\Constraints\Slug;
use Attributes\Strictify\Fields\Constraints\StartsWith;
use Attributes\Strictify\Fields\Constraints\Ulid;
use Attributes\Strictify\Fields\Constraints\Url;
use Attributes\Strictify\Fields\Constraints\Uuid;
use Attributes\Strictify\Fields\Constraints\Version;
use Attributes\Strictify\Fields\Constraints\Xdigit;
use Attributes\Wp\FastEndpoints\OpenApi\SchemaGenerator;
use Brain\Monkey;
use ReflectionProperty;

use function in_array;
use function preg_match;
use function str_replace;

beforeEach(function () {
    Monkey\setUp();
});

afterEach(function () {
    Monkey\tearDown();
});

mutates(SchemaGenerator::class);

/**
 * Returns the generated OpenAPI schema for a single property of an inline
 * model, so the attribute under test is declared right next to the assertion.
 */
function schemaFor(object $model, string $property): array
{
    $reflection = new ReflectionProperty($model, $property);

    return (new SchemaGenerator)->forType($reflection->getType(), $reflection->getAttributes());
}

/**
 * Returns the constraint instance declared on a single property of an inline
 * model, so a test can check the generated schema against the runtime
 * validation of the same attribute declaration.
 */
function constraintFor(object $model, string $property): object
{
    return (new ReflectionProperty($model, $property))->getAttributes()[0]->newInstance();
}

test('Alnum maps to its pattern', function () {
    $model = new class extends BaseModel {
        #[Alnum]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'pattern' => '^[A-Za-z0-9]*$']);
})->group('openapi', 'schema', 'constraints');

test('Alnum with extra characters maps to its pattern', function () {
    $model = new class extends BaseModel {
        #[Alnum(extra: '_-')]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'pattern' => '^[A-Za-z0-9_\-]*$']);
})->group('openapi', 'schema', 'constraints');

test('Alnum with regex-special extra characters escapes them in the pattern', function () {
    $model = new class extends BaseModel {
        #[Alnum(extra: ']^')]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    expect($schema)->toBe(['type' => 'string', 'pattern' => '^[A-Za-z0-9\\]\\^]*$']);

    // The pattern must agree with the runtime validation on every input
    foreach (['a]b', 'a^b', 'ab', 'a-b', 'a b', ''] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$schema['pattern'].'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('Alpha maps to its pattern', function () {
    $model = new class extends BaseModel {
        #[Alpha]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'pattern' => '^[A-Za-z]*$']);
})->group('openapi', 'schema', 'constraints');

test('Alpha with extra characters maps to its pattern', function () {
    $model = new class extends BaseModel {
        #[Alpha(extra: ' ')]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'pattern' => '^[A-Za-z ]*$']);
})->group('openapi', 'schema', 'constraints');

test('AlphaDash maps to its pattern', function () {
    $model = new class extends BaseModel {
        #[AlphaDash]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]*$']);
})->group('openapi', 'schema', 'constraints');

test('Ascii maps to its pattern', function () {
    $model = new class extends BaseModel {
        #[Ascii]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'pattern' => '^[\x00-\x7F]*$']);
})->group('openapi', 'schema', 'constraints');

test('Base64 maps to its pattern', function () {
    $model = new class extends BaseModel {
        #[Base64]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe([
            'type' => 'string',
            'pattern' => '^([A-Za-z0-9+/]{4})*([A-Za-z0-9+/]{2}==|[A-Za-z0-9+/]{3}=)?$',
        ]);
})->group('openapi', 'schema', 'constraints');

test('Digit maps to its pattern', function () {
    $model = new class extends BaseModel {
        #[Digit]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'pattern' => '^[0-9]+$']);
})->group('openapi', 'schema', 'constraints');

test('Xdigit maps to its pattern', function () {
    $model = new class extends BaseModel {
        #[Xdigit]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'pattern' => '^[0-9A-Fa-f]+$']);
})->group('openapi', 'schema', 'constraints');

test('Slug maps to its pattern', function () {
    $model = new class extends BaseModel {
        #[Slug]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$']);
})->group('openapi', 'schema', 'constraints');

test('HexRgbColor maps to its pattern', function () {
    $model = new class extends BaseModel {
        #[HexRgbColor]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe([
            'type' => 'string',
            'pattern' => '^#(?:[0-9A-Fa-f]{3,4}|[0-9A-Fa-f]{6}|[0-9A-Fa-f]{8})$',
        ]);
})->group('openapi', 'schema', 'constraints');

test('Domain maps to its pattern', function () {
    $model = new class extends BaseModel {
        #[Domain]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe([
            'type' => 'string',
            'pattern' => '^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,}$',
        ]);
})->group('openapi', 'schema', 'constraints');

test('MacAddress maps to its pattern', function () {
    $model = new class extends BaseModel {
        #[MacAddress]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'pattern' => '^([0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}$']);
})->group('openapi', 'schema', 'constraints');

test('Version maps to its pattern', function () {
    $model = new class extends BaseModel {
        #[Version]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe([
            'type' => 'string',
            'pattern' =>
                '^[vV]?(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)'
                    .'(?:-(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*))*)?'
                    .'(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$',
        ]);
})->group('openapi', 'schema', 'constraints');

test('Ulid maps to its pattern', function () {
    $model = new class extends BaseModel {
        #[Ulid]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe([
            'type' => 'string',
            'pattern' => '^[0-7][0-9A-HJ-KM-NP-TV-Za-hj-km-np-tv-z]{25}$',
        ]);
})->group('openapi', 'schema', 'constraints');

test('Regex maps to its pattern without the delimiters', function () {
    $model = new class extends BaseModel {
        #[Regex('#^[a-z]+$#')]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    expect($schema)->toBe(['type' => 'string', 'pattern' => '^[a-z]+$']);

    // The pattern must agree with the runtime validation on every input
    foreach (['abc', 'a', 'ABC', 'abc123', ''] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$schema['pattern'].'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('Regex with modifiers maps to the pattern without them', function () {
    $model = new class extends BaseModel {
        #[Regex('/^[a-z]+$/i')]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    // OpenAPI patterns carry no modifiers, so the runtime's case-insensitive
    // matching is not expressed in the schema
    expect($schema)->toBe(['type' => 'string', 'pattern' => '^[a-z]+$']);

    // The pattern must agree with the runtime validation on every input the
    // dropped modifier does not affect. Case-variant inputs like 'ABC' are
    // excluded on purpose: the runtime accepts them through the 'i' modifier,
    // which the schema cannot express
    foreach (['abc', 'a', 'abc123', ''] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$schema['pattern'].'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('In maps to an enum of its values', function () {
    $model = new class extends BaseModel {
        #[In('a', 'b', 'c')]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    expect($schema)->toBe(['type' => 'string', 'enum' => ['a', 'b', 'c']]);

    // The enum must accept exactly the inputs the runtime validation accepts
    foreach (['a', 'b', 'c', 'd', '', 'A', 'aa'] as $input) {
        expect($constraint->validate($input))->toBe(in_array($input, $schema['enum'], true));
    }
})->group('openapi', 'schema', 'constraints');

test('Uuid maps to the uuid format and a pattern', function () {
    $model = new class extends BaseModel {
        #[Uuid]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    expect($schema)->toBe([
        'type' => 'string',
        'format' => 'uuid',
        'pattern' => '^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}$',
    ]);

    // The pattern must agree with the runtime validation on every input
    foreach ([
        '550e8400-e29b-41d4-a716-446655440000',
        '550E8400-E29B-41D4-A716-446655440000',
        '550e8400e29b41d4a716446655440000',
        'g50e8400-e29b-41d4-a716-446655440000',
        '',
    ] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$schema['pattern'].'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('Email maps to the email format and a pattern', function () {
    $model = new class extends BaseModel {
        #[Email]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    $local = '[A-Za-z0-9.!#$%&\'*+\\\\/?^_`{|}\\\\~-]+';
    $label = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?';

    expect($schema)->toBe([
        'type' => 'string',
        'format' => 'email',
        'pattern' => '^'.$local.'@'.$label.'(?:\.'.$label.')*\.[A-Za-z0-9][A-Za-z0-9-]{0,61}[A-Za-z0-9]$',
    ]);

    // The pattern must agree with the runtime validation on every input. The
    // local-part class contains '~', so it is escaped before use as delimiter
    $pattern = str_replace('~', '\\~', $schema['pattern']);
    foreach ([
        'user@hotmail.com',
        'user.name+tag@gmail.com',
        'a@b.co',
        'user@localhost',
        'user@hotmail.c',
        'user@-hotmail.com',
        'user name@hotmail.com',
        'plainaddress',
        '',
    ] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$pattern.'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('Email with a domain restriction maps to a pattern', function () {
    $model = new class extends BaseModel {
        #[Email(domain: 'hotmail.com')]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    $hotmail = '[hH][oO][tT][mM][aA][iI][lL]\\.[cC][oO][mM]';
    $localPart = '[A-Za-z0-9.!#$%&\'*+\\\\/?^_`{|}\\\\~-]+';

    expect($schema)->toBe(['type' => 'string', 'pattern' => '^'.$localPart.'@('.$hotmail.')$']);

    // The pattern matches the allowed domain case-insensitively and rejects
    // any other, agreeing with the runtime validation on every input. The
    // local-part class contains '~', so it is escaped before use as delimiter
    $pattern = str_replace('~', '\\~', $schema['pattern']);
    foreach ([
        'user@hotmail.com',
        'user@HOTMAIL.COM',
        'User.Name+tag@hotmail.com',
        'user@gmail.com',
        'user@sub.hotmail.com',
        '',
    ] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$pattern.'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('Email with multiple domains maps to a pattern', function () {
    $model = new class extends BaseModel {
        #[Email(domain: ['hotmail.com', 'gmail.com'])]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    $hotmail = '[hH][oO][tT][mM][aA][iI][lL]\\.[cC][oO][mM]';
    $gmail = '[gG][mM][aA][iI][lL]\\.[cC][oO][mM]';
    $localPart = '[A-Za-z0-9.!#$%&\'*+\\\\/?^_`{|}\\\\~-]+';

    expect($schema)->toBe(['type' => 'string', 'pattern' => '^'.$localPart.'@('.$hotmail.'|'.$gmail.')$']);

    // The pattern matches each allowed domain case-insensitively and rejects
    // any other, agreeing with the runtime validation on every input
    $pattern = str_replace('~', '\\~', $schema['pattern']);
    foreach ([
        'user@hotmail.com',
        'user@gmail.com',
        'user@GMAIL.COM',
        'user@yahoo.com',
        'user@sub.gmail.com',
        '',
    ] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$pattern.'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('Email with an empty domain entry drops it from the pattern', function () {
    $model = new class extends BaseModel {
        #[Email(domain: ['hotmail.com', ''])]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    $hotmail = '[hH][oO][tT][mM][aA][iI][lL]\\.[cC][oO][mM]';
    $localPart = '[A-Za-z0-9.!#$%&\'*+\\\\/?^_`{|}\\\\~-]+';

    expect($schema)->toBe(['type' => 'string', 'pattern' => '^'.$localPart.'@('.$hotmail.')$']);

    $pattern = str_replace('~', '\\~', $schema['pattern']);
    foreach (['user@hotmail.com', 'user@gmail.com', ''] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$pattern.'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('Email with only an empty domain falls back to the unrestricted mapping', function () {
    $model = new class extends BaseModel {
        #[Email(domain: '')]
        public string $value;
    };

    $local = '[A-Za-z0-9.!#$%&\'*+\\\\/?^_`{|}\\\\~-]+';
    $label = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?';

    // An empty domain is malformed at runtime — it rejects every input — so
    // the generator drops it and falls back to the unrestricted mapping,
    // which accepts what the runtime rejects
    expect(schemaFor($model, 'value'))->toBe([
        'type' => 'string',
        'format' => 'email',
        'pattern' => '^'.$local.'@'.$label.'(?:\.'.$label.')*\.[A-Za-z0-9][A-Za-z0-9-]{0,61}[A-Za-z0-9]$',
    ]);
})->group('openapi', 'schema', 'constraints');

test('Url maps to the uri format and a pattern', function () {
    $model = new class extends BaseModel {
        #[Url]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    expect($schema)->toBe([
        'type' => 'string',
        'format' => 'uri',
        'pattern' => '^[A-Za-z][A-Za-z0-9+.-]*://[^\s]+$',
    ]);

    // The pattern must agree with the runtime validation on every input
    foreach ([
        'https://example.com',
        'HTTPS://EXAMPLE.COM/PATH?Q=1#F',
        'ftp://host/dir',
        'https://',
        'https:/example.com',
        'ht_tp://x',
        'not a url',
        '',
    ] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$schema['pattern'].'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('Url with a protocol restriction maps to a pattern', function () {
    $model = new class extends BaseModel {
        #[Url(protocol: 'https')]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    $https = '[hH][tT][tT][pP][sS]';

    expect($schema)->toBe(['type' => 'string', 'pattern' => '^('.$https.')://[^\s]+$']);

    // The pattern must agree with the runtime validation on every input
    foreach (['https://example.com', 'HTTPS://example.com', 'http://example.com', 'https://', ''] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$schema['pattern'].'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('Url with a domain restriction maps to a pattern', function () {
    $model = new class extends BaseModel {
        #[Url(domain: 'example.com')]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    $example = '[eE][xX][aA][mM][pP][lL][eE]\\.[cC][oO][mM]';

    expect($schema)->toBe([
        'type' => 'string',
        'pattern' => '^[A-Za-z][A-Za-z0-9+.-]*://([^/\s?#]*@)?('.$example.')(:[^/\s?#@]*)?([/?#][^\s]*)?$',
    ]);

    // The pattern must agree with the runtime validation on every input
    foreach ([
        'https://example.com',
        'https://EXAMPLE.com',
        'http://example.com/path?x=1#f',
        'https://user@example.com:8080/path',
        'https://sub.example.com/',
        'https://example.com.evil.com/',
        'https://example.com@evil.com/',
        'not a url',
        '',
    ] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$schema['pattern'].'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('Url with protocol and domain restrictions maps to a pattern', function () {
    $model = new class extends BaseModel {
        #[Url(protocol: 'https', domain: 'example.com')]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    $https = '[hH][tT][tT][pP][sS]';
    $example = '[eE][xX][aA][mM][pP][lL][eE]\\.[cC][oO][mM]';

    expect($schema)->toBe([
        'type' => 'string',
        'pattern' => '^('.$https.')://([^/\s?#]*@)?('.$example.')(:[^/\s?#@]*)?([/?#][^\s]*)?$',
    ]);

    // The pattern must agree with the runtime validation on every input
    foreach ([
        'https://example.com',
        'HTTPS://EXAMPLE.COM',
        'http://example.com/',
        'https://other.com/',
        '',
    ] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$schema['pattern'].'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('Url with multiple protocols and domains maps to a pattern', function () {
    $model = new class extends BaseModel {
        #[Url(protocol: ['https', 'http'], domain: ['example.com', 'example.org'])]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    $protocols = '[hH][tT][tT][pP][sS]|[hH][tT][tT][pP]';
    $domains = '[eE][xX][aA][mM][pP][lL][eE]\\.[cC][oO][mM]|[eE][xX][aA][mM][pP][lL][eE]\\.[oO][rR][gG]';

    expect($schema)->toBe([
        'type' => 'string',
        'pattern' => '^('.$protocols.')://([^/\s?#]*@)?('.$domains.')(:[^/\s?#@]*)?([/?#][^\s]*)?$',
    ]);

    // The pattern must agree with the runtime validation on every input
    foreach (['https://example.com', 'http://example.org', 'ftp://example.com', 'https://other.com/', ''] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$schema['pattern'].'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('Url with a separator-suffixed protocol entry trims it like the runtime', function () {
    $model = new class extends BaseModel {
        #[Url(protocol: 'https://')]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    $https = '[hH][tT][tT][pP][sS]';

    expect($schema)->toBe(['type' => 'string', 'pattern' => '^('.$https.')://[^\s]+$']);

    foreach (['https://example.com', 'http://example.com', ''] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$schema['pattern'].'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('Url with an empty domain entry drops it from the pattern', function () {
    $model = new class extends BaseModel {
        #[Url(domain: ['example.com', ''])]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    $example = '[eE][xX][aA][mM][pP][lL][eE]\\.[cC][oO][mM]';

    expect($schema)->toBe([
        'type' => 'string',
        'pattern' => '^[A-Za-z][A-Za-z0-9+.-]*://([^/\s?#]*@)?('.$example.')(:[^/\s?#@]*)?([/?#][^\s]*)?$',
    ]);

    foreach (['https://example.com', 'https://other.com/', ''] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$schema['pattern'].'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('Url with only empty entries falls back to the unrestricted mapping', function () {
    $model = new class extends BaseModel {
        #[Url(protocol: '', domain: [''])]
        public string $value;
    };

    // Empty entries are malformed at runtime — they reject every input — so
    // the generator drops them and falls back to the unrestricted mapping,
    // which accepts what the runtime rejects
    expect(schemaFor($model, 'value'))->toBe([
        'type' => 'string',
        'format' => 'uri',
        'pattern' => '^[A-Za-z][A-Za-z0-9+.-]*://[^\s]+$',
    ]);
})->group('openapi', 'schema', 'constraints');

test('Ip without version maps to a pattern matching both families', function () {
    $model = new class extends BaseModel {
        #[Ip]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    // The pattern enumerates the IPv6 compression forms, so it is pinned by
    // behavior rather than by a literal
    expect($schema['pattern'])->toStartWith('^(?:')->toEndWith(')$');
    expect($schema)->not->toHaveKey('format');

    // The pattern must agree with the runtime validation on every input.
    // Inputs the runtime accepts beyond the standard IPv6 grammar — a
    // dotted-quad outside the final position or repeated, like '1.2.3.4::1'
    // — are excluded: the pattern follows the standard grammar (see ipSchema)
    foreach ([
        '0.0.0.0',
        '255.255.255.255',
        '1.2.3.4',
        '256.1.1.1',
        '01.2.3.4',
        '1.2.3',
        '::',
        '::1',
        '1::',
        '1:2:3:4:5:6:7:8',
        '2001:db8::1',
        '1:2:3:4:5:6:7:8:9',
        '::ffff:1.2.3.4',
        '1:2:3:4:5:6:1.2.3.4',
        '1::2::3',
        '12345::',
        'not an ip',
        '',
    ] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$schema['pattern'].'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('Ip v4 maps to an IPv4 pattern', function () {
    $model = new class extends BaseModel {
        #[Ip('v4')]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    $octet = '25[0-5]|2[0-4]\d|1\d\d|[1-9]\d|\d';

    expect($schema)->toBe([
        'type' => 'string',
        'pattern' => '^(?:(?:'.$octet.')\.){3}(?:'.$octet.')$',
    ]);

    // The pattern must agree with the runtime validation on every input
    foreach ([
        '0.0.0.0',
        '255.255.255.255',
        '1.2.3.4',
        '256.1.1.1',
        '01.2.3.4',
        '1.2.3',
        '::1',
        '1.2.3.4.5',
        '',
    ] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$schema['pattern'].'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('Ip v6 maps to an IPv6 pattern', function () {
    $model = new class extends BaseModel {
        #[Ip('v6')]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    // The pattern enumerates the IPv6 compression forms, so it is pinned by
    // behavior rather than by a literal. Inputs the runtime accepts beyond
    // the standard grammar — a dotted-quad outside the final position or
    // repeated, like '1.2.3.4::1' — are excluded (see ipSchema)
    expect($schema['pattern'])->toStartWith('^(?:')->toEndWith(')$');
    expect($schema)->not->toHaveKey('format');

    foreach ([
        '::',
        '::1',
        '1::',
        '1:2:3:4:5:6:7:8',
        '2001:db8::1',
        '::ffff:1.2.3.4',
        '1:2:3:4:5:6:1.2.3.4',
        '1:2:3:4:5:6:7:8:9',
        '1::2::3',
        '12345::',
        '1.2.3.4',
        'fe80::1%eth0',
        '',
    ] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$schema['pattern'].'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('DateTime with default format maps to date-time', function () {
    $model = new class extends BaseModel {
        #[DateTime]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'format' => 'date-time']);
})->group('openapi', 'schema', 'constraints');

test('DateTime with Y-m-d format maps to date', function () {
    $model = new class extends BaseModel {
        #[DateTime(format: 'Y-m-d')]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'format' => 'date']);
})->group('openapi', 'schema', 'constraints');

test('DateTime d/m/Y maps to a pattern', function () {
    $model = new class extends BaseModel {
        #[DateTime(format: 'd/m/Y')]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe([
            'type' => 'string',
            'pattern' => '^(0?[1-9]|[12]\d|3[01])/(0?[1-9]|1[0-2])/\d{1,4}$',
        ]);
})->group('openapi', 'schema', 'constraints');

test('DateTime d/m/Y H:i maps to a pattern', function () {
    $model = new class extends BaseModel {
        #[DateTime(format: 'd/m/Y H:i')]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe([
            'type' => 'string',
            'pattern' => '^(0?[1-9]|[12]\d|3[01])/(0?[1-9]|1[0-2])/\d{1,4}\s*([01]?\d|2[0-3]):[0-5]\d$',
        ]);
})->group('openapi', 'schema', 'constraints');

test('DateTime h:i A maps to a pattern', function () {
    $model = new class extends BaseModel {
        #[DateTime(format: 'h:i A')]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe([
            'type' => 'string',
            'pattern' => '^(\d|1[0-2]):[0-5]\d\s*([Aa][Mm]|[Pp][Mm])$',
        ]);
})->group('openapi', 'schema', 'constraints');

test('DateTime with microseconds maps to a pattern', function () {
    $model = new class extends BaseModel {
        #[DateTime(format: 'Y-m-d\TH:i:s.uP')]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe([
            'type' => 'string',
            'pattern' => '^\d{1,4}-(0?[1-9]|1[0-2])-(0?[1-9]|[12]\d|3[01])T([01]?\d|2[0-3]):[0-5]\d:[0-5]\d\.\d{1,6}([Zz]|[+-]\d{1,2}:\d{2})$',
        ]);
})->group('openapi', 'schema', 'constraints');

test('DateTime with textual day and month maps to a pattern', function () {
    $model = new class extends BaseModel {
        #[DateTime(format: 'D, d M Y')]
        public string $value;
    };

    $schema = schemaFor($model, 'value');

    expect($schema['pattern'])
        ->toStartWith('^([mM][oO][nN]')
        ->toContain('[dD][eE][cC]([eE][mM][bB][eE][rR])?')
        ->toEndWith('\d{1,4}$');
})->group('openapi', 'schema', 'constraints');

test('DateTime with timezone maps to a plain string', function () {
    $model = new class extends BaseModel {
        #[DateTime(format: 'd/m/Y H:i:s e')]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string']);
})->group('openapi', 'schema', 'constraints');

test('DateTime with composite format c maps to a plain string', function () {
    $model = new class extends BaseModel {
        #[DateTime(format: 'c')]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string']);
})->group('openapi', 'schema', 'constraints');

test('StartsWith maps to a pattern', function () {
    $model = new class extends BaseModel {
        #[StartsWith('https://', 'http://')]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'pattern' => '^(https://|http://)']);
})->group('openapi', 'schema', 'constraints');

test('StartsWith with regex-special values quotes them in the pattern', function () {
    $model = new class extends BaseModel {
        #[StartsWith('a.b', 'c+d')]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    expect($schema)->toBe(['type' => 'string', 'pattern' => '^(a\\.b|c\\+d)']);

    // The pattern must agree with the runtime validation on every input
    foreach (['a.bx', 'axbx', 'c+d', 'cdd', 'xa.b', ''] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$schema['pattern'].'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('EndsWith maps to a pattern', function () {
    $model = new class extends BaseModel {
        #[EndsWith('.png', '.jpg')]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'pattern' => '(\.png|\.jpg)$']);
})->group('openapi', 'schema', 'constraints');

test('Contains on strings maps to a pattern', function () {
    $model = new class extends BaseModel {
        #[Contains('foo', 'bar')]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'pattern' => '^(?=.*foo)(?=.*bar).*$']);
})->group('openapi', 'schema', 'constraints');

test('Contains on strings with regex-special values quotes them in the pattern', function () {
    $model = new class extends BaseModel {
        #[Contains('a.b')]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    expect($schema)->toBe(['type' => 'string', 'pattern' => '^(?=.*a\\.b).*$']);

    // The pattern must agree with the runtime validation on every input
    foreach (['xa.by', 'axby', 'a.b', ''] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$schema['pattern'].'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('ContainsAny on strings maps to a pattern', function () {
    $model = new class extends BaseModel {
        #[ContainsAny('foo', 'bar')]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'pattern' => '(foo|bar)']);
})->group('openapi', 'schema', 'constraints');

test('ContainsAny on strings with regex-special values quotes them in the pattern', function () {
    $model = new class extends BaseModel {
        #[ContainsAny('a.b', 'c+d')]
        public string $value;
    };

    $schema = schemaFor($model, 'value');
    $constraint = constraintFor($model, 'value');

    expect($schema)->toBe(['type' => 'string', 'pattern' => '(a\\.b|c\\+d)']);

    // The pattern must agree with the runtime validation on every input
    foreach (['xa.by', 'axby', 'zc+dx', 'zcddx', ''] as $input) {
        expect($constraint->validate($input))->toBe(preg_match('~'.$schema['pattern'].'~', $input) === 1);
    }
})->group('openapi', 'schema', 'constraints');

test('Contains on arrays maps to allOf contains', function () {
    $model = new class extends BaseModel {
        #[Contains('x')]
        public array $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe([
            'type' => 'array',
            'allOf' => [['contains' => ['const' => 'x']]],
        ]);
})->group('openapi', 'schema', 'constraints');

test('ContainsAny on arrays maps to contains anyOf', function () {
    $model = new class extends BaseModel {
        #[ContainsAny('x', 'y')]
        public array $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe([
            'type' => 'array',
            'contains' => ['anyOf' => [['const' => 'x'], ['const' => 'y']]],
        ]);
})->group('openapi', 'schema', 'constraints');

test('Size on strings maps to minLength and maxLength', function () {
    $model = new class extends BaseModel {
        #[Size(2, 5)]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'minLength' => 2, 'maxLength' => 5]);
})->group('openapi', 'schema', 'constraints');

test('Size on arrays maps to minItems and maxItems', function () {
    $model = new class extends BaseModel {
        #[Size(1, 3)]
        public array $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'array', 'minItems' => 1, 'maxItems' => 3]);
})->group('openapi', 'schema', 'constraints');

test('Size with only a min maps to minLength on strings', function () {
    $model = new class extends BaseModel {
        #[Size(min: 3)]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'minLength' => 3]);
})->group('openapi', 'schema', 'constraints');

test('Size with only a max maps to maxLength on strings', function () {
    $model = new class extends BaseModel {
        #[Size(max: 4)]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string', 'maxLength' => 4]);
})->group('openapi', 'schema', 'constraints');

test('Size with only a min maps to minItems on arrays', function () {
    $model = new class extends BaseModel {
        #[Size(min: 2)]
        public array $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'array', 'minItems' => 2]);
})->group('openapi', 'schema', 'constraints');

test('Size with only a max maps to maxItems on arrays', function () {
    $model = new class extends BaseModel {
        #[Size(max: 2)]
        public array $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'array', 'maxItems' => 2]);
})->group('openapi', 'schema', 'constraints');

test('Size without bounds leaves the schema unchanged', function () {
    $model = new class extends BaseModel {
        #[Size]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string']);
})->group('openapi', 'schema', 'constraints');

test('Positive maps to exclusiveMinimum 0', function () {
    $model = new class extends BaseModel {
        #[Positive]
        public int $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'integer', 'exclusiveMinimum' => 0]);
})->group('openapi', 'schema', 'constraints');

test('Negative maps to exclusiveMaximum 0', function () {
    $model = new class extends BaseModel {
        #[Negative]
        public int $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'integer', 'exclusiveMaximum' => 0]);
})->group('openapi', 'schema', 'constraints');

test('Min maps to minimum', function () {
    $model = new class extends BaseModel {
        #[Min(5)]
        public int $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'integer', 'minimum' => 5]);
})->group('openapi', 'schema', 'constraints');

test('Max maps to maximum', function () {
    $model = new class extends BaseModel {
        #[Max(10)]
        public int $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'integer', 'maximum' => 10]);
})->group('openapi', 'schema', 'constraints');

test('Between maps to minimum and maximum', function () {
    $model = new class extends BaseModel {
        #[Between(1, 10)]
        public int $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'integer', 'minimum' => 1, 'maximum' => 10]);
})->group('openapi', 'schema', 'constraints');

test('MultipleOf maps to multipleOf', function () {
    $model = new class extends BaseModel {
        #[MultipleOf(3)]
        public int $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'integer', 'multipleOf' => 3]);
})->group('openapi', 'schema', 'constraints');

test('Even maps to multipleOf 2', function () {
    $model = new class extends BaseModel {
        #[Even]
        public int $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'integer', 'multipleOf' => 2]);
})->group('openapi', 'schema', 'constraints');

test('Odd is left unmapped', function () {
    $model = new class extends BaseModel {
        #[Odd]
        public int $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'integer']);
})->group('openapi', 'schema', 'constraints');

test('PrimeNumber is left unmapped', function () {
    $model = new class extends BaseModel {
        #[PrimeNumber]
        public int $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'integer']);
})->group('openapi', 'schema', 'constraints');

test('CreditCard is left unmapped', function () {
    $model = new class extends BaseModel {
        #[CreditCard]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string']);
})->group('openapi', 'schema', 'constraints');

test('Iban is left unmapped', function () {
    $model = new class extends BaseModel {
        #[Iban]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string']);
})->group('openapi', 'schema', 'constraints');

test('Isbn is left unmapped', function () {
    $model = new class extends BaseModel {
        #[Isbn]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string']);
})->group('openapi', 'schema', 'constraints');

test('Json is left unmapped', function () {
    $model = new class extends BaseModel {
        #[Json]
        public string $value;
    };

    expect(schemaFor($model, 'value'))
        ->toBe(['type' => 'string']);
})->group('openapi', 'schema', 'constraints');
