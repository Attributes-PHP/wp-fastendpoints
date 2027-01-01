<?php

/**
 * Holds tests for the constraint mappings of the SchemaGenerator class: every
 * strictify constraint with a faithful OpenAPI expression, and the ones left
 * unmapped because OpenAPI cannot express them.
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
use Attributes\Strictify\Fields\Constraints\Ip;
use Attributes\Strictify\Fields\Constraints\Isbn;
use Attributes\Strictify\Fields\Constraints\Json;
use Attributes\Strictify\Fields\Constraints\MacAddress;
use Attributes\Strictify\Fields\Constraints\Odd;
use Attributes\Strictify\Fields\Constraints\PrimeNumber;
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

beforeEach(function () {
    Monkey\setUp();
});

afterEach(function () {
    Monkey\tearDown();
});

class ConstraintFixture extends BaseModel
{
    #[Alnum]
    public string $alnum;

    #[Alnum(extra: '_-')]
    public string $alnumExtra;

    #[Alpha]
    public string $alpha;

    #[Alpha(extra: ' ')]
    public string $alphaExtra;

    #[AlphaDash]
    public string $alphaDash;

    #[Ascii]
    public string $ascii;

    #[Base64]
    public string $base64;

    #[Digit]
    public string $digit;

    #[Xdigit]
    public string $xdigit;

    #[Slug]
    public string $slug;

    #[HexRgbColor]
    public string $hexColor;

    #[Domain]
    public string $domain;

    #[MacAddress]
    public string $mac;

    #[Version]
    public string $version;

    #[Ulid]
    public string $ulid;

    #[Uuid]
    public string $uuid;

    #[Email]
    public string $email;

    #[Email(domain: 'hotmail.com')]
    public string $emailDomain;

    #[Email(domain: ['hotmail.com', 'gmail.com'])]
    public string $emailDomains;

    #[Url]
    public string $url;

    #[Ip]
    public string $ip;

    #[Ip('v4')]
    public string $ipv4;

    #[Ip('v6')]
    public string $ipv6;

    #[DateTime]
    public string $dateTime;

    #[DateTime(format: 'Y-m-d')]
    public string $date;

    #[DateTime(format: 'd/m/Y')]
    public string $dateCustom;

    #[DateTime(format: 'd/m/Y H:i')]
    public string $dateTimeCustom;

    #[DateTime(format: 'h:i A')]
    public string $time12;

    #[DateTime(format: 'Y-m-d\TH:i:s.uP')]
    public string $dateTimeMicro;

    #[DateTime(format: 'D, d M Y')]
    public string $dateTextual;

    #[DateTime(format: 'd/m/Y H:i:s e')]
    public string $dateTimeZone;

    #[DateTime(format: 'c')]
    public string $dateComposite;

    #[StartsWith('https://', 'http://')]
    public string $startsWith;

    #[EndsWith('.png', '.jpg')]
    public string $endsWith;

    #[Contains('foo', 'bar')]
    public string $contains;

    #[ContainsAny('foo', 'bar')]
    public string $containsAny;

    #[Contains('x')]
    public array $containsArray;

    #[ContainsAny('x', 'y')]
    public array $containsAnyArray;

    #[Size(2, 5)]
    public string $sizeString;

    #[Size(1, 3)]
    public array $sizeArray;

    #[Even]
    public int $even;

    #[Odd]
    public int $odd;

    #[PrimeNumber]
    public int $prime;

    #[CreditCard]
    public string $creditCard;

    #[Iban]
    public string $iban;

    #[Isbn]
    public string $isbn;

    #[Json]
    public string $json;
}

mutates(SchemaGenerator::class);

function constraintProperties(): array
{
    $generator = new SchemaGenerator;
    $generator->forModel(ConstraintFixture::class);

    return $generator->getComponents()['ConstraintFixture']['properties'];
}

test('string constraints map to their patterns', function () {
    $properties = constraintProperties();

    expect($properties['alnum'])
        ->toBe(['type' => 'string', 'pattern' => '^[A-Za-z0-9]*$'])
        ->and($properties['alnumExtra'])
        ->toBe(['type' => 'string', 'pattern' => '^[A-Za-z0-9_\-]*$'])
        ->and($properties['alpha'])
        ->toBe(['type' => 'string', 'pattern' => '^[A-Za-z]*$'])
        ->and($properties['alphaExtra'])
        ->toBe(['type' => 'string', 'pattern' => '^[A-Za-z ]*$'])
        ->and($properties['alphaDash'])
        ->toBe(['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]*$'])
        ->and($properties['ascii'])
        ->toBe(['type' => 'string', 'pattern' => '^[\x00-\x7F]*$'])
        ->and($properties['base64'])
        ->toBe([
            'type' => 'string',
            'pattern' => '^([A-Za-z0-9+/]{4})*([A-Za-z0-9+/]{2}==|[A-Za-z0-9+/]{3}=)?$',
        ])
        ->and($properties['digit'])
        ->toBe(['type' => 'string', 'pattern' => '^[0-9]+$'])
        ->and($properties['xdigit'])
        ->toBe(['type' => 'string', 'pattern' => '^[0-9A-Fa-f]+$'])
        ->and($properties['slug'])
        ->toBe(['type' => 'string', 'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$'])
        ->and($properties['hexColor'])
        ->toBe([
            'type' => 'string',
            'pattern' => '^#(?:[0-9A-Fa-f]{3,4}|[0-9A-Fa-f]{6}|[0-9A-Fa-f]{8})$',
        ])
        ->and($properties['domain'])
        ->toBe([
            'type' => 'string',
            'pattern' => '^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,}$',
        ])
        ->and($properties['mac'])
        ->toBe(['type' => 'string', 'pattern' => '^([0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}$'])
        ->and($properties['version'])
        ->toBe([
            'type' => 'string',
            'pattern' =>
                '^[vV]?(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)'
                    .'(?:-(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*))*)?'
                    .'(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$',
        ])
        ->and($properties['ulid'])
        ->toBe([
            'type' => 'string',
            'pattern' => '^[0-7][0-9A-HJ-KM-NP-TV-Za-hj-km-np-tv-z]{25}$',
        ]);
})->group('openapi', 'schema', 'constraints');

test('format constraints map to OpenAPI formats', function () {
    $properties = constraintProperties();

    expect($properties['uuid'])
        ->toBe(['type' => 'string', 'format' => 'uuid'])
        ->and($properties['email'])
        ->toBe(['type' => 'string', 'format' => 'email'])
        ->and($properties['url'])
        ->toBe(['type' => 'string', 'format' => 'uri'])
        ->and($properties['ipv4'])
        ->toBe(['type' => 'string', 'format' => 'ipv4'])
        ->and($properties['ipv6'])
        ->toBe(['type' => 'string', 'format' => 'ipv6'])
        ->and($properties['dateTime'])
        ->toBe(['type' => 'string', 'format' => 'date-time'])
        ->and($properties['date'])
        ->toBe(['type' => 'string', 'format' => 'date']);
})->group('openapi', 'schema', 'constraints');

test('email with a domain restriction maps to a pattern', function () {
    $properties = constraintProperties();

    $hotmail = '[hH][oO][tT][mM][aA][iI][lL]\\.[cC][oO][mM]';
    $gmail = '[gG][mM][aA][iI][lL]\\.[cC][oO][mM]';
    $localPart = '[A-Za-z0-9.!#$%&\'*+\\\\/?^_`{|}\\\\~-]+';

    expect($properties['emailDomain'])
        ->toBe(['type' => 'string', 'pattern' => '^'.$localPart.'@('.$hotmail.')$'])
        ->and($properties['emailDomains'])
        ->toBe(['type' => 'string', 'pattern' => '^'.$localPart.'@('.$hotmail.'|'.$gmail.')$']);
})->group('openapi', 'schema', 'constraints');

test('prefix, suffix and membership constraints map to patterns and contains', function () {
    $properties = constraintProperties();

    expect($properties['startsWith'])
        ->toBe(['type' => 'string', 'pattern' => '^(https://|http://)'])
        ->and($properties['endsWith'])
        ->toBe(['type' => 'string', 'pattern' => '(\.png|\.jpg)$'])
        ->and($properties['contains'])
        ->toBe(['type' => 'string', 'pattern' => '^(?=.*foo)(?=.*bar).*$'])
        ->and($properties['containsAny'])
        ->toBe(['type' => 'string', 'pattern' => '(foo|bar)'])
        ->and($properties['containsArray'])
        ->toBe([
            'type' => 'array',
            'allOf' => [['contains' => ['const' => 'x']]],
        ])
        ->and($properties['containsAnyArray'])
        ->toBe([
            'type' => 'array',
            'contains' => ['anyOf' => [['const' => 'x'], ['const' => 'y']]],
        ]);
})->group('openapi', 'schema', 'constraints');

test('size and even constraints map to numeric keywords', function () {
    $properties = constraintProperties();

    expect($properties['sizeString'])
        ->toBe(['type' => 'string', 'minLength' => 2, 'maxLength' => 5])
        ->and($properties['sizeArray'])
        ->toBe(['type' => 'array', 'minItems' => 1, 'maxItems' => 3])
        ->and($properties['even'])
        ->toBe(['type' => 'integer', 'multipleOf' => 2]);
})->group('openapi', 'schema', 'constraints');

test('custom datetime formats map to patterns', function () {
    $properties = constraintProperties();

    expect($properties['dateCustom'])
        ->toBe([
            'type' => 'string',
            'pattern' => '^(0?[1-9]|[12]\d|3[01])/(0?[1-9]|1[0-2])/\d{1,4}$',
        ])
        ->and($properties['dateTimeCustom'])
        ->toBe([
            'type' => 'string',
            'pattern' => '^(0?[1-9]|[12]\d|3[01])/(0?[1-9]|1[0-2])/\d{1,4}\s*([01]?\d|2[0-3]):[0-5]\d$',
        ])
        ->and($properties['time12'])
        ->toBe([
            'type' => 'string',
            'pattern' => '^(\d|1[0-2]):[0-5]\d\s*([Aa][Mm]|[Pp][Mm])$',
        ])
        ->and($properties['dateTimeMicro'])
        ->toBe([
            'type' => 'string',
            'pattern' => '^\d{1,4}-(0?[1-9]|1[0-2])-(0?[1-9]|[12]\d|3[01])T([01]?\d|2[0-3]):[0-5]\d:[0-5]\d\.\d{1,6}([Zz]|[+-]\d{1,2}:\d{2})$',
        ]);

    // textual names expand to case-insensitive short-or-full alternations
    expect($properties['dateTextual']['pattern'])
        ->toStartWith('^([mM][oO][nN]')
        ->toContain('[dD][eE][cC]([eE][mM][bB][eE][rR])?')
        ->toEndWith('\d{1,4}$');
})->group('openapi', 'schema', 'constraints');

test('constraints without an OpenAPI expression are left unmapped', function () {
    $properties = constraintProperties();

    expect($properties['ip'])
        ->toBe(['type' => 'string'])
        ->and($properties['dateTimeZone'])
        ->toBe(['type' => 'string'])
        ->and($properties['dateComposite'])
        ->toBe(['type' => 'string'])
        ->and($properties['odd'])
        ->toBe(['type' => 'integer'])
        ->and($properties['prime'])
        ->toBe(['type' => 'integer'])
        ->and($properties['creditCard'])
        ->toBe(['type' => 'string'])
        ->and($properties['iban'])
        ->toBe(['type' => 'string'])
        ->and($properties['isbn'])
        ->toBe(['type' => 'string'])
        ->and($properties['json'])
        ->toBe(['type' => 'string']);
})->group('openapi', 'schema', 'constraints');
