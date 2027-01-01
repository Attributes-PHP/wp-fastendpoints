<?php

/**
 * Holds logic to convert strictify models and type-hints into OpenAPI schemas
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\OpenApi;

use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Fields\Alias;
use Attributes\Strictify\Fields\Constraints\Alnum;
use Attributes\Strictify\Fields\Constraints\Alpha;
use Attributes\Strictify\Fields\Constraints\AlphaDash;
use Attributes\Strictify\Fields\Constraints\Ascii;
use Attributes\Strictify\Fields\Constraints\Base64;
use Attributes\Strictify\Fields\Constraints\Between;
use Attributes\Strictify\Fields\Constraints\Contains;
use Attributes\Strictify\Fields\Constraints\ContainsAny;
use Attributes\Strictify\Fields\Constraints\DateTime as DateTimeConstraint;
use Attributes\Strictify\Fields\Constraints\Digit;
use Attributes\Strictify\Fields\Constraints\Domain;
use Attributes\Strictify\Fields\Constraints\Email;
use Attributes\Strictify\Fields\Constraints\EndsWith;
use Attributes\Strictify\Fields\Constraints\Even;
use Attributes\Strictify\Fields\Constraints\HexRgbColor;
use Attributes\Strictify\Fields\Constraints\In;
use Attributes\Strictify\Fields\Constraints\Ip;
use Attributes\Strictify\Fields\Constraints\MacAddress;
use Attributes\Strictify\Fields\Constraints\Max;
use Attributes\Strictify\Fields\Constraints\Min;
use Attributes\Strictify\Fields\Constraints\MultipleOf;
use Attributes\Strictify\Fields\Constraints\Negative;
use Attributes\Strictify\Fields\Constraints\Positive;
use Attributes\Strictify\Fields\Constraints\Regex;
use Attributes\Strictify\Fields\Constraints\Size;
use Attributes\Strictify\Fields\Constraints\Slug;
use Attributes\Strictify\Fields\Constraints\StartsWith;
use Attributes\Strictify\Fields\Constraints\Ulid;
use Attributes\Strictify\Fields\Constraints\Url;
use Attributes\Strictify\Fields\Constraints\Uuid;
use Attributes\Strictify\Fields\Constraints\Version;
use Attributes\Strictify\Fields\Constraints\Xdigit;
use Attributes\Strictify\Fields\Dict;
use Attributes\Strictify\Fields\Intersection;
use Attributes\Strictify\Fields\NoSerialize;
use Attributes\Strictify\Fields\Sensitive;
use Attributes\Strictify\Fields\Sequence;
use Attributes\Strictify\Fields\Union;
use Attributes\Strictify\ModelConfigs;
use Attributes\Strictify\Type;
use BackedEnum;
use DateTimeInterface;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionEnum;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use UnitEnum;

use function array_fill;
use function array_key_exists;
use function array_map;
use function array_replace;
use function enum_exists;
use function implode;
use function in_array;
use function is_int;
use function is_string;
use function is_subclass_of;
use function lcfirst;
use function preg_match;
use function preg_replace;
use function preg_replace_callback;
use function str_ends_with;
use function str_replace;
use function strlen;
use function strtolower;
use function strtoupper;
use function strtr;
use function substr;
use function ucwords;

/**
 * Derives OpenAPI schemas from the same metadata strictify validates against:
 * type-hints, field attributes and model configs. Models are registered as
 * components and referenced through $ref, so recursive models are supported.
 */
final class SchemaGenerator
{
    /**
     * Component schemas collected while generating, keyed by class short name
     *
     * @var array<string, array>
     */
    private array $components = [];

    /**
     * Retrieves the component schemas collected so far
     *
     * @return array<string, array>
     */
    public function getComponents(): array
    {
        return $this->components;
    }

    /**
     * Retrieves the schema of a strictify model, registering it as a component
     *
     * @param  string  $class  A BaseModel subclass.
     */
    public function forModel(string $class): array
    {
        $reflection = new ReflectionClass($class);
        $name = $reflection->getShortName();
        if (! array_key_exists($name, $this->components)) {
            // Files the name first so recursive models resolve to a $ref
            $this->components[$name] = [];
            $this->components[$name] = $this->modelSchema($reflection);
        }

        return ['$ref' => "#/components/schemas/$name"];
    }

    /**
     * Retrieves the schema for a reflected type, refined by the field
     * attributes declared next to it (Sequence, Dict, Union, constraints)
     *
     * @param  array<ReflectionAttribute>  $attributes  Attributes declared on the property or parameter.
     */
    public function forType(?ReflectionType $type, array $attributes = []): array
    {
        $schema = $this->typeSchema($type);

        foreach ($attributes as $attribute) {
            $name = $attribute->getName();
            if ($name === Alias::class || $name === NoSerialize::class || $name === Sensitive::class) {
                continue;
            }

            $instance = $attribute->newInstance();
            match (true) {
                $instance instanceof Sequence,
                $instance instanceof Dict,
                $instance instanceof Union,
                $instance instanceof Intersection,
                    => $schema = $this->specSchema($instance),
                $instance instanceof Positive => $schema += ['exclusiveMinimum' => 0],
                $instance instanceof Negative => $schema += ['exclusiveMaximum' => 0],
                $instance instanceof Min => $schema['minimum'] = $instance->value,
                $instance instanceof Max => $schema['maximum'] = $instance->value,
                $instance instanceof Between => $schema += [
                    'minimum' => $instance->min,
                    'maximum' => $instance->max,
                ],
                $instance instanceof MultipleOf => $schema['multipleOf'] = $instance->value,
                $instance instanceof Regex => $schema['pattern'] = $this->pattern($instance->regex),
                $instance instanceof In => $schema['enum'] = $instance->values,
                default => $schema = $this->constraintSchema($instance, $schema),
            };
        }

        return $schema;
    }

    /**
     * Maps a strictify constraint onto the schema being built. Patterns carry
     * the validation, hand-written from the constraint's runtime semantics,
     * because most OpenAPI tools treat formats as annotations only. Formats
     * stay alongside the pattern where they are accurate (Uuid, Email and Url
     * without restrictions); once a constructor argument restricts Email or
     * Url beyond what the format expresses, the pattern takes over alone. Ip
     * always maps to a pattern — no format covers both families — adjusted to
     * the declared version. Constraints without a faithful OpenAPI expression
     * — Odd, PrimeNumber, the checksummed identifiers (CreditCard, Iban,
     * Isbn), Json, and DateTime's timezone — are returned unchanged.
     * Non-constraint attributes (Alias, NoSerialize, ...) also pass through
     * untouched.
     */
    private function constraintSchema(object $instance, array $schema): array
    {
        return match (true) {
            $instance instanceof Email => $this->emailSchema($instance, $schema),
            $instance instanceof Uuid => $this->uuidSchema($schema),
            $instance instanceof Url => $this->urlSchema($instance, $schema),
            $instance instanceof Ip => $this->ipSchema($instance, $schema),
            $instance instanceof DateTimeConstraint => $this->dateTimeSchema($instance, $schema),
            $instance instanceof Ulid => array_replace($schema, [
                'pattern' => '^[0-7][0-9A-HJ-KM-NP-TV-Za-hj-km-np-tv-z]{25}$',
            ]),
            $instance instanceof Digit => array_replace($schema, ['pattern' => '^[0-9]+$']),
            $instance instanceof Xdigit => array_replace($schema, ['pattern' => '^[0-9A-Fa-f]+$']),
            $instance instanceof Slug => array_replace($schema, ['pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$']),
            $instance instanceof HexRgbColor => array_replace($schema, [
                'pattern' => '^#(?:[0-9A-Fa-f]{3,4}|[0-9A-Fa-f]{6}|[0-9A-Fa-f]{8})$',
            ]),
            $instance instanceof Domain => array_replace($schema, [
                'pattern' => '^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,}$',
            ]),
            $instance instanceof MacAddress => array_replace($schema, [
                'pattern' => '^([0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}$',
            ]),
            $instance instanceof Version => array_replace($schema, [
                'pattern' =>
                    '^[vV]?(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)'
                        .'(?:-(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*))*)?'
                        .'(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$',
            ]),
            $instance instanceof Base64 => array_replace($schema, [
                'pattern' => '^([A-Za-z0-9+/]{4})*([A-Za-z0-9+/]{2}==|[A-Za-z0-9+/]{3}=)?$',
            ]),
            $instance instanceof Ascii => array_replace($schema, ['pattern' => '^[\x00-\x7F]*$']),
            $instance instanceof AlphaDash => array_replace($schema, ['pattern' => '^[A-Za-z0-9_-]*$']),
            $instance instanceof Alnum => array_replace($schema, [
                'pattern' => '^[A-Za-z0-9'.$this->charClass($instance->extra).']*$',
            ]),
            $instance instanceof Alpha => array_replace($schema, [
                'pattern' => '^[A-Za-z'.$this->charClass($instance->extra).']*$',
            ]),
            $instance instanceof StartsWith, $instance instanceof EndsWith => $this->alternationSchema(
                $instance,
                $schema,
            ),
            $instance instanceof Contains, $instance instanceof ContainsAny => $this->containsSchema(
                $instance,
                $schema,
            ),
            $instance instanceof Size => $this->sizeSchema($instance, $schema),
            $instance instanceof Even => array_replace($schema, ['multipleOf' => 2]),
            default => $schema,
        };
    }

    /**
     * Uuid maps to the format plus a pattern of the runtime's exact shape:
     * 36 characters, dashes at fixed positions, hex digits elsewhere
     */
    private function uuidSchema(array $schema): array
    {
        $pattern = '^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}$';

        return $schema + ['format' => 'uuid', 'pattern' => $pattern];
    }

    /**
     * Email maps to the format plus a pattern of the runtime's own shape
     * when no domain is restricted: the local part and the domain labels
     * mirror the constraint's pattern, and the final label must be at least
     * two characters — the runtime's TLD rule. With a domain restriction the
     * format alone would accept any provider, so the pattern pins the local
     * part to a case-insensitive alternation of the allowed domains instead,
     * matching the runtime's strcasecmp comparison, and the format gives way
     * to it. Empty domain entries are malformed at runtime and dropped; when
     * none remain the unrestricted mapping is the fallback. Domains without
     * a dot or with a one-letter TLD can never validate at runtime — the
     * restricted pattern stays faithful to the domain match itself.
     */
    private function emailSchema(Email $email, array $schema): array
    {
        $local = '[A-Za-z0-9.!#$%&\'*+\\\\/?^_`{|}\\\\~-]+';
        $label = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?';
        $any = '^'.$local.'@'.$label.'(?:\.'.$label.')*\.[A-Za-z0-9][A-Za-z0-9-]{0,61}[A-Za-z0-9]$';

        if ($email->domain === null) {
            return $schema + ['format' => 'email', 'pattern' => $any];
        }

        $domains = [];
        foreach ((array) $email->domain as $domain) {
            if ($domain === '') {
                continue;
            }
            $domains[] = $this->ci($this->quote($domain));
        }

        if ($domains === []) {
            return $schema + ['format' => 'email', 'pattern' => $any];
        }

        return array_replace($schema, [
            'pattern' => '^'.$local.'@('.implode('|', $domains).')$',
        ]);
    }

    /**
     * Url maps to the format plus the runtime's base pattern when neither
     * protocol nor domain is restricted. With a restriction the format alone
     * would accept any scheme or host, so a pattern pins them to a
     * case-insensitive alternation of the allowed values, matching the
     * runtime's strcasecmp comparison. The pattern
     * mirrors the runtime's parsing: the scheme is the part before "://", and
     * the host is the authority (up to the first "/", "?" or "#") after the
     * last "@" and before the first ":", so an optional userinfo and port are
     * tolerated around the pinned host. Protocol entries lose the separators
     * the runtime tolerates ("https", "https:" and "https://" all mean the
     * same scheme). Empty entries are malformed at runtime and dropped; a
     * part with none left is unrestricted, and when neither part restricts
     * anything the unrestricted mapping is the fallback. Entries that can
     * never match at runtime (a protocol outside the scheme character class,
     * a domain declared with a port) still pin the match itself, like Email's
     * domains.
     */
    private function urlSchema(Url $url, array $schema): array
    {
        $protocols = $this->urlEntries($url->protocol, true);
        $domains = $this->urlEntries($url->domain, false);

        $scheme = $protocols === null
            ? '[A-Za-z][A-Za-z0-9+.-]*'
            : '('.implode('|', $protocols).')';

        $rest = $domains === null
            ? '[^\s]+$'
            : '([^/\s?#]*@)?('.implode('|', $domains).')(:[^/\s?#@]*)?([/?#][^\s]*)?$';

        $pattern = '^'.$scheme.'://'.$rest;

        if ($protocols === null && $domains === null) {
            // The format stays as the annotation; the pattern validates
            return $schema + ['format' => 'uri', 'pattern' => $pattern];
        }

        return array_replace($schema, ['pattern' => $pattern]);
    }

    /**
     * Normalizes a Url protocol or domain argument into the pattern's
     * alternation entries: regex-quoted and case-insensitive, like the
     * runtime's strcasecmp match. Returns null when the argument is null or
     * holds no entry left after dropping the empty ones.
     *
     * @return array<string>|null
     */
    private function urlEntries(string|array|null $values, bool $trimSeparator): ?array
    {
        if ($values === null) {
            return null;
        }

        $entries = [];
        foreach ((array) $values as $value) {
            if ($trimSeparator) {
                if (str_ends_with($value, '://')) {
                    $value = substr($value, 0, -3);
                } elseif (str_ends_with($value, ':')) {
                    $value = substr($value, 0, -1);
                }
            }

            if ($value === '') {
                continue;
            }

            $entries[] = $this->ci($this->quote($value));
        }

        return $entries === [] ? null : $entries;
    }

    /**
     * Ip maps to a pattern of the family it declares — IPv4, IPv6, or either
     * when no version is set, since no format covers both. The IPv4 pattern
     * follows the runtime's octet rules exactly: one to three digits, no
     * leading zero, at most 255. The IPv6 pattern enumerates the standard
     * grammar — groups of one to four hex digits, a single '::' standing for
     * at least one group, an optional trailing dotted-quad counting as two
     * groups — because those group counts cannot be expressed with plain
     * quantifiers. The runtime additionally accepts dotted-quads in
     * non-final positions or repeated, a leniency beyond RFC 4291 that no
     * standard validator shares; the pattern deliberately stays with the
     * standard grammar rather than enumerating that.
     */
    private function ipSchema(Ip $ip, array $schema): array
    {
        $v4 = $this->ipv4Pattern();
        $v6 = $this->ipv6Pattern();

        $body = match ($ip->version) {
            'v4' => $v4,
            'v6' => $v6,
            default => '(?:'.$v4.'|'.$v6.')',
        };

        return array_replace($schema, ['pattern' => '^'.$body.'$']);
    }

    /**
     * The IPv4 body without anchors: four dot-separated octets
     */
    private function ipv4Pattern(): string
    {
        $octet = '25[0-5]|2[0-4]\d|1\d\d|[1-9]\d|\d';

        return '(?:(?:'.$octet.')\.){3}(?:'.$octet.')';
    }

    /**
     * The IPv6 body without anchors: an alternation enumerating every
     * standard form, built from the hex group and the IPv4 body
     */
    private function ipv6Pattern(): string
    {
        $h = '[0-9A-Fa-f]{1,4}';
        $v4 = $this->ipv4Pattern();

        $bodies = [
            // Full form: eight groups, or six groups and a trailing dotted-quad
            $h.'(?::'.$h.'){7}',
            $h.'(?::'.$h.'){5}:'.$v4,
        ];

        // Compressed forms: one '::' with $before groups ahead of it and the
        // rest behind it, the explicit groups totalling at most seven
        for ($before = 0; $before <= 7; $before++) {
            $head = implode(':', array_fill(0, $before, $h));
            $tail = $before === 7 ? '' : '(?:'.$h.'(?::'.$h.'){0,'.(6 - $before).'})?';

            $bodies[] = $head.'::'.$tail;
        }

        // The same with the dotted-quad last: weighing two groups, at most
        // five explicit groups may accompany it
        for ($before = 0; $before <= 5; $before++) {
            $head = implode(':', array_fill(0, $before, $h));

            $bodies[] = $head.'::(?:'.$h.':){0,'.(5 - $before).'}'.$v4;
        }

        return '(?:'.implode('|', $bodies).')';
    }

    /**
     * DateTime maps the formats OpenAPI can express natively — a plain date and
     * an RFC 3339 date-time — to their format. Any other format is documented
     * the FastAPI way: a pattern derived from the PHP format tokens, so the
     * schema shows the expected shape while the runtime validator keeps doing
     * the real parsing. Formats using tokens without a faithful expression
     * (timezone names, output-only tokens) stay unmapped.
     */
    private function dateTimeSchema(DateTimeConstraint $constraint, array $schema): array
    {
        $format = match ($constraint->format) {
            'Y-m-d' => 'date',
            'Y-m-d\\TH:i:sP', 'X-m-d\\TH:i:sP' => 'date-time',
            default => null,
        };
        if ($format !== null) {
            return $schema + ['format' => $format];
        }

        $pattern = $this->dateFormatPattern($constraint->format);

        return $pattern === null ? $schema : array_replace($schema, ['pattern' => $pattern]);
    }

    /**
     * Converts a PHP date format into an ECMA-262 pattern, token by token.
     * Returns null when the format uses a token without a faithful expression.
     * The fragments mirror the parser's leniency: day and month fields accept
     * one or two digits, the year one to four, minutes and seconds exactly two,
     * textual names are case-insensitive and accept short and full forms, and
     * a space in the format matches any whitespace run, including none.
     * Calendar validity (February 30th) is enforced at runtime only.
     */
    private function dateFormatPattern(string $format): ?string
    {
        if ($format === '') {
            return '^$';
        }

        $pattern = '';
        $length = strlen($format);
        for ($i = 0; $i < $length; $i++) {
            $char = $format[$i];
            if ($char === '\\') {
                $i++;
                if ($i >= $length) {
                    return null;
                }
                $pattern .= $this->quote($format[$i]);
                continue;
            }

            $fragment = match ($char) {
                'd', 'j' => '(0?[1-9]|[12]\d|3[01])',
                'm', 'n' => '(0?[1-9]|1[0-2])',
                'Y' => '\d{1,4}',
                'y' => '\d{1,2}',
                'X', 'x' => '[+-]?\d+',
                'H', 'G' => '([01]?\d|2[0-3])',
                'h', 'g' => '(\d|1[0-2])',
                'i', 's' => '[0-5]\d',
                'u' => '\d{1,6}',
                'v' => '\d{1,3}',
                'a', 'A' => '([Aa][Mm]|[Pp][Mm])',
                'D', 'l' => $this->dayNamePattern(),
                'M', 'F' => $this->monthNamePattern(),
                'S' => '([Ss][Tt]|[Nn][Dd]|[Rr][Dd]|[Tt][Hh])',
                'O' => '([+-]\d{3,4}|[+-]\d{2}:\d{2})',
                'P', 'p' => '([Zz]|[+-]\d{1,2}:\d{2})',
                'U' => '-?\d+',
                ' ', "\t" => '\s*',
                '!', '|', '+' => '',
                'e', 'T', 'Z', 'I', 'N', 'w', 'z', 'W', 'o', 'L', 'B', 'c', 'r', 't' => null,
                default => $this->quote($char),
            };
            if ($fragment === null) {
                return null;
            }
            $pattern .= $fragment;
        }

        return '^'.$pattern.'$';
    }

    /**
     * Day names as a case-insensitive alternation of their short and full
     * forms, which is what the parser accepts for both D and l.
     */
    private function dayNamePattern(): string
    {
        return (
            '('
            .$this->ci(implode('|', [
                'Mon(day)?',
                'Tue(sday)?',
                'Wed(nesday)?',
                'Thu(rsday)?',
                'Fri(day)?',
                'Sat(urday)?',
                'Sun(day)?',
            ]))
            .')'
        );
    }

    /**
     * Month names as a case-insensitive alternation of their short and full
     * forms, which is what the parser accepts for both M and F.
     */
    private function monthNamePattern(): string
    {
        return (
            '('
            .$this->ci(implode('|', [
                'Jan(uary)?',
                'Feb(ruary)?',
                'Mar(ch)?',
                'Apr(il)?',
                'May',
                'Jun(e)?',
                'Jul(y)?',
                'Aug(ust)?',
                'Sep(tember)?',
                'Oct(ober)?',
                'Nov(ember)?',
                'Dec(ember)?',
            ]))
            .')'
        );
    }

    /**
     * Expands every letter of a literal into a case-insensitive character class
     */
    private function ci(string $literal): string
    {
        return (string) preg_replace_callback(
            '/[A-Za-z]/',
            static fn (array $matches): string => '['.strtolower($matches[0]).strtoupper($matches[0]).']',
            $literal,
        );
    }

    /**
     * StartsWith and EndsWith accept any of their declared values: an
     * alternation anchored at the corresponding end. Empty lists and empty
     * values are malformed at runtime and left unmapped.
     */
    private function alternationSchema(StartsWith|EndsWith $constraint, array $schema): array
    {
        $values = $this->quotedValues($constraint->values);

        if ($values === []) {
            return $schema;
        }

        $alternation = '('.implode('|', $values).')';

        return array_replace($schema, [
            'pattern' => $constraint instanceof StartsWith ? '^'.$alternation : $alternation.'$',
        ]);
    }

    /**
     * Contains requires every declared value, ContainsAny at least one. On
     * strings that is a lookahead chain (all) or an alternation (any); on
     * arrays the JSON Schema contains keyword, which only applies to arrays,
     * so both forms can coexist for union type-hints. Explicitly non-string,
     * non-array type-hints are malformed at runtime and left unmapped.
     */
    private function containsSchema(Contains|ContainsAny $constraint, array $schema): array
    {
        if ($constraint->values === []) {
            return $schema;
        }

        $any = $constraint instanceof ContainsAny;
        ['string' => $stringForm, 'array' => $arrayForm] = $this->valueForms($schema);

        if ($stringForm) {
            $quoted = array_map($this->quote(...), array_map(strval(...), $constraint->values));
            $pattern = $any
                ? '('.implode('|', $quoted).')'
                : '^'.implode('', array_map(static fn (string $q): string => '(?=.*'.$q.')', $quoted)).'.*$';
            $schema['pattern'] = $pattern;
        }

        if ($arrayForm) {
            $constants = array_map(static fn (string|int|float $v): array => ['const' => $v], $constraint->values);
            if ($any) {
                $schema['contains'] = ['anyOf' => $constants];
            } else {
                $schema['allOf'] = [
                    ...($schema['allOf'] ?? []),
                    ...array_map(static fn (array $const): array => ['contains' => $const], $constants),
                ];
            }
        }

        return $schema;
    }

    /**
     * Size bounds a string's length or an array's item count, so the keywords
     * follow the type-hint: minLength/maxLength for strings, minItems/maxItems
     * for arrays. Bounds-free sizes are no-ops, and explicitly non-string,
     * non-array type-hints are malformed at runtime.
     */
    private function sizeSchema(Size $size, array $schema): array
    {
        if ($size->min === null && $size->max === null) {
            return $schema;
        }

        ['string' => $stringForm, 'array' => $arrayForm] = $this->valueForms($schema);

        if ($stringForm) {
            if ($size->min !== null) {
                $schema['minLength'] = $size->min;
            }
            if ($size->max !== null) {
                $schema['maxLength'] = $size->max;
            }
        }

        if ($arrayForm) {
            if ($size->min !== null) {
                $schema['minItems'] = $size->min;
            }
            if ($size->max !== null) {
                $schema['maxItems'] = $size->max;
            }
        }

        return $schema;
    }

    /**
     * Which value forms a schema can take: string, array, or both when the
     * type-hint is a union of them or declares no type. An explicit type that
     * is neither is malformed for these constraints and yields neither form.
     *
     * @return array{string: bool, array: bool}
     */
    private function valueForms(array $schema): array
    {
        $types = (array) ($schema['type'] ?? []);

        if ($types === []) {
            return ['string' => true, 'array' => true];
        }

        return [
            'string' => in_array('string', $types, true),
            'array' => in_array('array', $types, true),
        ];
    }

    /**
     * The declared values as regex-quoted strings, dropping the empty strings
     * that would match every value (malformed at runtime)
     *
     * @param  array<string|int|float>  $values
     * @return array<string>
     */
    private function quotedValues(array $values): array
    {
        $quoted = [];
        foreach ($values as $value) {
            $string = (string) $value;
            if ($string === '') {
                continue;
            }
            $quoted[] = $this->quote($string);
        }

        return $quoted;
    }

    /**
     * Escapes the characters that are special inside a regex character class
     */
    private function charClass(string $chars): string
    {
        return strtr($chars, ['\\' => '\\\\', ']' => '\\]', '-' => '\\-', '^' => '\\^']);
    }

    /**
     * Escapes the characters that are special in an ECMA-262 pattern outside a
     * character class
     */
    private function quote(string $value): string
    {
        return strtr($value, [
            '\\' => '\\\\',
            '^' => '\\^',
            '$' => '\\$',
            '.' => '\\.',
            '|' => '\\|',
            '?' => '\\?',
            '*' => '\\*',
            '+' => '\\+',
            '(' => '\\(',
            ')' => '\\)',
            '[' => '\\[',
            ']' => '\\]',
            '{' => '\\{',
            '}' => '\\}',
        ]);
    }

    /**
     * Builds the component schema of a model from its public properties
     *
     * @param  ReflectionClass<BaseModel>  $class
     */
    private function modelSchema(ReflectionClass $class): array
    {
        $configs = ($class->getAttributes(ModelConfigs::class)[0] ?? null)?->newInstance();
        $generator = $configs?->getAliasGenerator();

        $properties = [];
        $required = [];
        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }

            $attributes = $property->getAttributes();
            $name = $this->fieldName($property, $generator, $attributes);
            $schema = $this->forType($property->getType(), $attributes);

            // A declared default is documented in the schema: it is the value
            // hydration falls back to when the payload omits the key. A null
            // default is already expressed by the nullable type, so it is left out.
            if ($property->hasDefaultValue() && $property->getDefaultValue() !== null) {
                $schema['default'] = $property->getDefaultValue();
            }

            // Responses never serialize these properties (ResponseMiddleware),
            // but requests still hydrate them, so they stay in the schema as
            // write-only: accepted in a request payload, never sent back
            foreach ($attributes as $attribute) {
                $attributeName = $attribute->getName();
                if ($attributeName === NoSerialize::class || $attributeName === Sensitive::class) {
                    $schema['writeOnly'] = true;
                    break;
                }
            }

            $properties[$name] = $schema;

            $type = $property->getType();
            if (! $property->hasDefaultValue() && ! ($type?->allowsNull() ?? true)) {
                $required[] = $name;
            }
        }

        $schema = [
            'type' => 'object',
            'properties' => $properties,
        ];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        if ($configs?->getExtra() === 'forbid') {
            $schema['additionalProperties'] = false;
        }

        return $schema;
    }

    /**
     * Retrieves the schema of a reflected type-hint
     */
    private function typeSchema(?ReflectionType $type): array
    {
        if ($type === null) {
            return [];
        }

        if ($type instanceof ReflectionUnionType) {
            $arms = array_map($this->typeSchema(...), $type->getTypes());

            return count($arms) === 1 ? $arms[0] : ['oneOf' => $arms];
        }

        if ($type instanceof ReflectionIntersectionType) {
            return ['allOf' => array_map($this->typeSchema(...), $type->getTypes())];
        }

        /** @var ReflectionNamedType $type */
        $schema = $this->namedTypeSchema($type);

        if ($type->getName() === 'null') {
            return $schema;
        }

        return $type->allowsNull() ? $this->makeNullable($schema) : $schema;
    }

    /**
     * Retrieves the schema of a single named type
     */
    private function namedTypeSchema(ReflectionNamedType $type): array
    {
        $name = $type->getName();
        if ($type->isBuiltin()) {
            return match ($name) {
                'int' => ['type' => 'integer'],
                'float' => ['type' => 'number'],
                'string' => ['type' => 'string'],
                'bool', 'true', 'false' => ['type' => 'boolean'],
                'array', 'iterable' => ['type' => 'array'],
                'object' => ['type' => 'object'],
                'null' => ['type' => 'null'],
                default => [],
            };
        }

        if (is_subclass_of($name, BaseModel::class)) {
            return $this->forModel($name);
        }

        if (enum_exists($name)) {
            return $this->enumSchema($name);
        }

        if (is_subclass_of($name, DateTimeInterface::class)) {
            return ['type' => 'string', 'format' => 'date-time'];
        }

        return [];
    }

    /**
     * Retrieves the schema of an enum: its backing values, or the case names
     * for pure enums, which is what strictify serializes them to
     *
     * @param  class-string<UnitEnum>  $class
     */
    private function enumSchema(string $class): array
    {
        $enum = new ReflectionEnum($class);
        $backingType = $enum->getBackingType()?->getName();

        return [
            'type' => $backingType === 'int' ? 'integer' : 'string',
            'enum' => array_map(
                static fn (UnitEnum $case): int|string => $case instanceof BackedEnum ? $case->value : $case->name,
                $class::cases(),
            ),
        ];
    }

    /**
     * Retrieves the schema of a Sequence field attribute
     */
    private function sequenceSchema(Sequence $sequence): array
    {
        $schema = [
            'type' => 'array',
            'items' => $this->specSchema($sequence->of),
        ];
        if ($sequence->uniqueValues) {
            $schema['uniqueItems'] = true;
        }

        return $schema;
    }

    /**
     * Retrieves the schema of a Dict field attribute. JSON object keys are
     * always strings, so the key type is not represented.
     */
    private function dictSchema(Dict $dict): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => $this->specSchema($dict->of),
        ];
    }

    /**
     * Retrieves the schema of a Sequence/Dict/Union arm declaration
     */
    private function specSchema(mixed $spec): array
    {
        return match (true) {
            $spec instanceof Type => $this->typeEnumSchema($spec),
            $spec instanceof Sequence => $this->sequenceSchema($spec),
            $spec instanceof Dict => $this->dictSchema($spec),
            $spec instanceof Union => ['oneOf' => array_map($this->specSchema(...), $spec->of)],
            $spec instanceof Intersection => ['allOf' => array_map($this->specSchema(...), $spec->of)],
            is_int($spec) => ($enum = Type::tryFrom($spec)) ? $this->typeEnumSchema($enum) : [],
            is_string($spec) && is_subclass_of($spec, BaseModel::class) => $this->forModel($spec),
            is_string($spec) && enum_exists($spec) => $this->enumSchema($spec),
            default => [],
        };
    }

    /**
     * Retrieves the schema of a strictify Type enum case
     */
    private function typeEnumSchema(Type $type): array
    {
        return match ($type) {
            Type::int => ['type' => 'integer'],
            Type::float => ['type' => 'number'],
            Type::string => ['type' => 'string'],
            Type::bool => ['type' => 'boolean'],
            Type::sequence => ['type' => 'array'],
            Type::dict, Type::object => ['type' => 'object'],
            Type::null => ['type' => 'null'],
        };
    }

    /**
     * Adds nullability to a schema using OpenAPI 3.1 type arrays. A null arm
     * is appended to the type array for plain schemas, added to the enum values
     * for enumerations, and expressed as a oneOf option for $ref schemas.
     */
    private function makeNullable(array $schema): array
    {
        if (isset($schema['type']) && is_string($schema['type'])) {
            $schema['type'] = [$schema['type'], 'null'];
            if (isset($schema['enum']) && is_array($schema['enum'])) {
                $schema['enum'][] = null;
            }

            return $schema;
        }

        return ['oneOf' => [$schema, ['type' => 'null']]];
    }

    /**
     * Resolves the payload name of a property or parameter: the Alias
     * attribute wins, then the alias generator, then the declared name
     */
    public function fieldName(
        ReflectionProperty|ReflectionParameter $reflection,
        ?string $generator,
        ?array $attributes = null,
    ): string {
        foreach ($attributes ?? $reflection->getAttributes() as $attribute) {
            if ($attribute->getName() !== Alias::class) {
                continue;
            }

            $arguments = $attribute->getArguments();

            return $arguments[0] ?? $arguments['name'];
        }

        return match ($generator) {
            'snake' => strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $reflection->getName())),
            'kebab' => str_replace('_', '-', $this->fieldName($reflection, 'snake', $attributes)),
            'pascal' => str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $reflection->getName()))),
            'camel' => lcfirst($this->fieldName($reflection, 'pascal', $attributes)),
            default => $reflection->getName(),
        };
    }

    /**
     * Strips the delimiters and modifiers of a PHP regex, which OpenAPI
     * patterns do not carry
     */
    private function pattern(string $regex): string
    {
        if (preg_match('/^([^a-zA-Z0-9\s])((?:\\\\.|(?!\1).)*)\1[a-zA-Z]*$/s', $regex, $matches)) {
            return $matches[2];
        }

        return $regex;
    }
}
