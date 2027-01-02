email-parse
===========

[![Support on Patreon](https://img.shields.io/badge/Patreon-Support%20Me-f96854?logo=patreon)](https://www.patreon.com/cw/MatthewJMucklo)

[![CI](https://github.com/mmucklo/email-parse/workflows/CI/badge.svg)](https://github.com/mmucklo/email-parse/actions)
[![codecov](https://codecov.io/gh/mmucklo/email-parse/branch/master/graph/badge.svg)](https://codecov.io/gh/mmucklo/email-parse)
[![Quality Gate Status](https://sonarcloud.io/api/project_badges/measure?project=mmucklo_email-parse&metric=alert_status)](https://sonarcloud.io/summary/overall?id=mmucklo_email-parse)
[![Maintainability Rating](https://sonarcloud.io/api/project_badges/measure?project=mmucklo_email-parse&metric=sqale_rating)](https://sonarcloud.io/summary/overall?id=mmucklo_email-parse)
[![Latest Stable Version](https://img.shields.io/packagist/v/mmucklo/email-parse.svg)](https://packagist.org/packages/mmucklo/email-parse)
[![Total Downloads](https://img.shields.io/packagist/dt/mmucklo/email-parse.svg)](https://packagist.org/packages/mmucklo/email-parse)
[![PHP Version](https://img.shields.io/badge/php-%5E8.1-blue)](https://www.php.net)
[![License](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)

Email\Parse is a batch email address parser with configurable RFC compliance levels (RFC 5322, RFC 6531/6532, RFC 2822). Supports internationalized email addresses (UTF-8 local parts and IDN domains).

It parses a list of 1 to n email addresses separated by comma and whitespace by default, with configurable separators (e.g. semicolon).

**Other docs:** [Cookbook (recipes)](docs/cookbook.md) · [CHANGELOG](CHANGELOG.md) · [UPGRADE guide](UPGRADE.md) · [DESIGN / RFC reference](DESIGN.md) · [ARCHITECTURE](ARCHITECTURE.md) · [ROADMAP](ROADMAP.md)

Installation:
-------------

```bash
composer require mmucklo/email-parse
```

Usage:
------

### Basic Usage

```php
use Email\Parse;
use Email\ParseOptions;

// One address, by the rules of RFC 5322.
$parser = new Parse(null, ParseOptions::rfc5322());
$address = $parser->parseSingle('john@example.com');
echo $address->localPart;           // "john"
echo $address->domain;              // "example.com"
if ($address->invalid) {
    echo $address->invalidReasonCode->value;
}

// A list.
$result = $parser->parseMultiple('a@a.com, b@b.com');
foreach ($result->emailAddresses as $addr) { /* ... */ }

// Streaming for large batches (v3.2+) — yields one address at a time.
foreach ($parser->parseStream($csvRows) as $addr) {
    if ($addr->invalid) continue;
    // ...
}

// Serialization (v3.3+)
$parsed = $parser->parseSingle('"J Doe" <j@example.com>');
(string) $parsed;        // "j@example.com" — Stringable returns simple_address
$parsed->canonical();    // 'J Doe <j@example.com>' — minimal RFC 5322 quoting
$parsed->toArray();      // legacy array shape, for mixed-API code
$parsed->toJson();       // JSON string
```

Without options, `new Parse()` follows the permissive rules of v2.x and also refuses `%` and `!` in an address. New code should pass a preset.

`parseSingle()` ignores text after the address (`a@example.com text`) and raises a deprecation notice, because 4.0 rejects it. `->withAllowTextAfterAddress(false)` rejects it now, and `true` keeps ignoring it without a notice.

Input must be UTF-8. Convert anything else first: `mb_convert_encoding($email, 'UTF-8', 'ISO-8859-1')`. The second argument of the parse methods names another encoding, but the output stays in it, and local parts and domains must then be ASCII.

### Advanced Usage with ParseOptions

You can configure separator behavior and other parsing options using `ParseOptions`:

```php
use Email\Parse;
use Email\ParseOptions;

// Example 1: Use comma and semicolon as separators (default behavior includes whitespace)
$options = new ParseOptions([], [',', ';']);
$parser = new Parse(null, $options);
$result = $parser->parseMultiple("a@aaa.com; b@bbb.com, c@ccc.com");

// Example 2: Disable whitespace as separator (only comma and semicolon work)
$options = new ParseOptions([], [',', ';'], false);
$parser = new Parse(null, $options);
$result = $parser->parseMultiple("a@aaa.com; b@bbb.com"); // Works - uses semicolon
$result = $parser->parseMultiple("a@aaa.com b@bbb.com");  // Won't split - whitespace not a separator

// Example 3: Names with spaces always work regardless of whitespace separator setting
$options = new ParseOptions([], [',', ';'], false);
$parser = new Parse(null, $options);
$result = $parser->parseMultiple("John Doe <john@example.com>, Jane Smith <jane@example.com>");
// Returns 2 valid emails with names preserved
```

### RFC Compliance Presets

The parser provides factory methods on `ParseOptions` for common RFC compliance levels:

```php
use Email\Parse;
use Email\ParseOptions;

// RFC 5321 — Strict ASCII (SMTP Mailbox syntax)
$options = ParseOptions::rfc5321();
$parser = new Parse(null, $options);

// RFC 6531 — Strict Internationalized (full UTF-8 + NFC normalization)
$options = ParseOptions::rfc6531();
$parser = new Parse(null, $options);
$result = $parser->parseSingle('müller@münchen.de');  // Valid UTF-8 address

// RFC 5322 — message headers (recommended)
$options = ParseOptions::rfc5322();
$parser = new Parse(null, $options);

// RFC 2822 — Maximum compatibility
$options = ParseOptions::rfc2822();
$parser = new Parse(null, $options);

// Legacy — v2.x default behavior
$options = new ParseOptions();
$parser = new Parse(null, $options);
```

**Preset Comparison:**

| Preset | Standard | UTF-8 Support | Obsolete Syntax | Use Case |
|--------|----------|---------------|-----------------|----------|
| `rfc6531()` | RFC 6531/6532 | Full (NFC normalization) | No | International apps with UTF-8 emails |
| `rfc5321()` | RFC 5321 | In names only | No | Modern ASCII-only SMTP validation |
| `rfc5322()` | RFC 5322 | In names only | Source routes; no extra dots | **Recommended default** (v3.0+) |
| `rfc2822()` | RFC 2822 | In names only | Source routes, dots anywhere in the local part | Legacy system integration |
| `new ParseOptions()` | Legacy | Permissive | No | **v2.x backward-compatible default** |

In 3.10 the presets still accept some addresses that their RFC does not allow, such as `user@münchen.de` under `rfc5322()`, and raise a deprecation notice. 4.0 rejects them. [UPGRADE.md](UPGRADE.md#addresses-that-40-rejects) lists them, with the option that accepts or rejects each one without a notice.

**RFC 6531 Features (`rfc6531()`):**
- UTF-8 characters in local-part and domain (e.g., `日本語@example.jp`)
- Unicode normalization (NFC per RFC 6532 §3.1)
- C0/C1 control character rejection (RFC 5321 §4.1.2, RFC 6530 §10.1)
- Internationalized domains (IDN) with punycode output (`includeDomainAscii = true`)
- Length limits in octets (multi-byte UTF-8 counts as multiple octets)
- Needs the `intl` extension for NFC

**Example:**
```php
// UTF-8 email address validation
$options = ParseOptions::rfc6531();
$parser = new Parse(null, $options);

$result = $parser->parseSingle('José.García@españa.es');
// Valid: UTF-8 characters allowed in rfc6531() preset

$result = $parser->parseSingle('.user@example.com');
// Invalid: Leading dot not allowed (dot-atom restrictions still apply)
```

### Customizing Rules

Each preset sets a combination of boolean rule properties. Rule properties are **readonly** (v3.1+) — override them via fluent `withX()` builders that return new instances:

```php
$options = ParseOptions::rfc6531()
    ->withRequireFqdn(false)          // Allow single-label domains
    ->withIncludeDomainAscii(false);  // Don't output punycode domain
$parser = new Parse(null, $options);
```

**Available Rule Properties:**

| Property | Default | Description |
|----------|---------|-------------|
| **Local-Part Rules** | | |
| `allowUtf8LocalPart` | `true` | Allow UTF-8 characters in local-part (RFC 6531) |
| `allowObsLocalPart` | `false` | Allow a quoted word joined to another (`"a".b@example.com`, RFC 5322 §4.4), and leading, trailing and consecutive dots, which no RFC allows |
| `allowQuotedString` | `true` | Allow quoted-string form in local-part |
| `validateQuotedContent` | `false` | Apply RFC 5321 §4.1.2 to a quoted local part: its characters, and that nothing is joined to it |
| `rejectEmptyQuotedLocalPart` | `false` | Reject `""@domain` (RFC 5321 EID 5414) |
| **Domain Rules** | | |
| `allowUtf8Domain` | `true` | Allow Unicode (U-label) domain names (RFC 5890/5891) |
| `allowDomainLiteral` | `true` | Allow address-literal form `[IP]` or `[IPv6:addr]` in domain (RFC 5321 §4.1.3) |
| `requireFqdn` | `false` | Require at least two domain labels (RFC 5321 §2.3.5) |
| `validateIpGlobalRange` | `true` | Validate IP addresses are in global range |
| `rejectTrailingDot` | `false` | Reject a trailing root-label dot (`user@example.com.`); RFC 5321 §4.1.2 `Domain` has none. `true` in `rfc5321()`, `rfc5322()` and `rfc6531()`, enforced from 4.0; otherwise stripped |
| **Character Validation** | | |
| `rejectC0Controls` | `false` | Reject C0 control characters U+0000-U+001F (RFC 5321) |
| `rejectC1Controls` | `false` | Reject C1 control characters U+0080-U+009F (RFC 6530) |
| `applyNfcNormalization` | `false` | Apply NFC Unicode normalization (RFC 6532 §3.1) |
| `validateDisplayNamePhrase` | `false` | Enforce RFC 5322 §3.2.5 phrase syntax on unquoted display names |
| `allowNameWithoutAngleAddr` | `true` | Accept a display name with no angle brackets (`John j@example.com`); RFC 5322 §3.4 requires `<…>`. `false` in `rfc5321()`, `rfc5322()` and `rfc6531()`, enforced from 4.0 |
| `separatorEndsDomainLiteral` | `false` | When a list entry is already invalid, let a separator inside `[…]` end it. RFC 5322 §3.4.1 makes it part of the literal, so by default `a@b@[1,x@y.com,2]` is one invalid entry; with `true`, `x@y.com` is returned (v3.10+) |
| `allowTextAfterAddress` | `false` | Let `parseSingle()` ignore text after the address (`a@example.com text`); enforced from 4.0, until then ignored with a notice |
| `lineBreakReplacement` | `null` | Patch accidental line breaks: `' '` if they are between words, `''` if they are inside one (`user@exam\nple.com`). See the [cookbook](docs/cookbook.md#patch-accidental-line-breaks) (v3.10+) |
| `trimSingleAddressWhitespace` | `false` | Let `parseSingle()` trim line breaks around the address, not only spaces and tabs |
| `strictMultiWhitespace` | `false` | In a list, do not accept whitespace inside an address (`local @example.com`) |
| `strictIdna` | `false` | Apply full IDNA2008 conformance on U-label domains (RFC 5891/5892/5893) |
| `allowObsRoute` | `false` | Accept RFC 5322 §4.4 obs-route source-routes like `<@host1,@host2:user@host3>` |
| `localPartNormalizer` | `null` | `?callable(string $local, string $domain): string` — domain-specific canonicalization hook (v3.3+); set via `withLocalPartNormalizer()` |
| **Length & Output** | | |
| `enforceLengthLimits` | `true` | Enforce RFC 5321 length limits (64/254/63) |
| `includeDomainAscii` | `false` | Include punycode `domain_ascii` in output |
| `detectConfusableDomain` | `false` | Set `domain_is_suspicious` for a domain that mixes scripts (`аpple.com` with a Cyrillic `а`); the address stays valid |

The defaults shown above are for `new ParseOptions()` (legacy). Each factory method sets its own combination — see the [source code](src/ParseOptions.php) for exact values.

### ParseOptions Constructor

The first four parameters, in order. The rules above follow them; pass those by name, or use the `withX()` builders.

```php
/**
 * @param array $bannedChars Array of characters to ban from email addresses (e.g., ['%', '!'])
 * @param array $separators Array of separator characters (default: [','])
 * @param bool $useWhitespaceAsSeparator Whether to treat whitespace/newlines as separators (default: true)
 * @param LengthLimits|null $lengthLimits Email length limits. Uses RFC defaults if not provided
 */
public function __construct(
    array $bannedChars = [],
    array $separators = [','],
    bool $useWhitespaceAsSeparator = true,
    ?LengthLimits $lengthLimits = null
)
```

### Configuring Length Limits

You can customize RFC 5321 length limits using the `LengthLimits` class:

```php
use Email\Parse;
use Email\ParseOptions;
use Email\LengthLimits;

// Use default RFC-compliant limits (64, 254, 63)
$options = new ParseOptions([], [','], true, LengthLimits::createDefault());

// Use relaxed limits for legacy systems (128, 512, 128)
$options = new ParseOptions([], [','], true, LengthLimits::createRelaxed());

// Custom limits
$limits = new LengthLimits(
    100,  // maxLocalPartLength (before @)
    300,  // maxTotalLength (entire email)
    100   // maxDomainLabelLength (each domain label)
);
$options = new ParseOptions([], [','], true, $limits);
$parser = new Parse(null, $options);
```

**Default RFC Limits:**
- Local part (before `@`): 64 octets (RFC 5321)
- Total email length: 254 octets (RFC 3696 EID 1690)
- Domain label: 63 octets (RFC 1035)

### Supported Separators

- **Comma (`,`)** - Configured via `$separators` parameter
- **Semicolon (`;`)** - Configured via `$separators` parameter
- **Whitespace (space, tab, newlines)** - Controlled by `$useWhitespaceAsSeparator` parameter

**Note:** When `useWhitespaceAsSeparator` is `false`, whitespace around an address is trimmed, and names can still contain spaces.

### Internationalized Domains (IDN)

The parser supports internationalized domain names per RFC 5890/5891. Unicode domains are normalized to ASCII (punycode) for validation and length enforcement, while the original Unicode domain is preserved.

The `domain_ascii` field is included in the output when `includeDomainAscii` is `true` on the `ParseOptions` instance. This is enabled by default in the `rfc6531()` preset.

```php
$options = ParseOptions::rfc6531();
$parser = new Parse(null, $options);
$result = $parser->parseSingle('user@bücher.de');
// $result->domain      === 'bücher.de'
// $result->domainAscii === 'xn--bcher-kva.de'
```

### Comment Extraction

RFC 5322 allows comments in email addresses using parentheses. The parser automatically extracts these comments and returns them in the `comments` array:

```php
use Email\Parse;

// Single comment
$result = (new Parse())->parseSingle('john@example.com (home address)');
// $result->comments === ['home address']

// Multiple comments
$result = (new Parse())->parseSingle('test(comment1)(comment2)@example.com');
// $result->comments === ['comment1', 'comment2']

// Nested comments
$result = (new Parse())->parseSingle('test@example.com (comment with (nested) parens)');
// $result->comments === ['comment with (nested) parens']

// No comments
$result = (new Parse())->parseSingle('test@example.com');
// $result->comments === []
```

Comments are stripped from the `address` field but preserved in `original_address`.

### Migration Guide

**Migrating from v2.x to v3.0:**

See [UPGRADE.md](UPGRADE.md) for the complete list of breaking changes, deprecations, and bug-fix behavior changes.

**Quick start:**

```php
// v2.x default (legacy behavior — still works in v3.0)
$parser = new Parse();

// v3.0 recommended default
$options = ParseOptions::rfc5322();
$parser = new Parse(null, $options);
```

**Key differences between legacy and `rfc5322()`:**
- `rfc5322()` rejects C0 control characters (`rejectC0Controls = true`)
- `rfc5322()` rejects a dot at the end of the local part
- From 4.0, `rfc5322()` rejects a trailing dot after the domain, a name without angle brackets, and an international domain; 3.10 raises a notice
- `rfc5322()` accepts source routes (`<@host:user@example.com>`)
- Legacy mode (`new ParseOptions()`) accepts a UTF-8 local part; `rfc5322()` does not

**Adding UTF-8 support:**

```php
// Use the rfc6531() preset for full internationalized email support
$options = ParseOptions::rfc6531();
$parser = new Parse(null, $options);
$result = $parser->parseSingle('müller@münchen.de');
```

### Array Format

`parse()` is deprecated since v3.10 and removed in 5.0. `toArray()` on a `ParsedEmailAddress` returns:

| Key | Value |
|-----|-------|
| `address` | The address with its name, without comments; empty if invalid |
| `original_address` | The text as given, comments included |
| `simple_address` | `local-part@domain`; empty if invalid |
| `name`, `name_parsed` | Display name with and without its quotes |
| `local_part`, `local_part_parsed` | Local part with and without its quotes |
| `domain_part` | The domain, or the IP address in brackets |
| `domain`, `ip` | One of the two; the other is empty |
| `domain_ascii` | Punycode domain, with `includeDomainAscii` |
| `invalid` | `true` if the address is not valid |
| `invalid_reason`, `invalid_reason_code` | Message and `ParseErrorCode`, or `null` |
| `comments` | List of the comments |
| `obs_route` | Source route, or `null` |
| `domain_is_suspicious` | Result of `detectConfusableDomain` |

On a `ParseResult` it returns `success` (every address is valid), `reason` (`null` on success) and `email_addresses`, a list of the above.

Other Examples:
---------------

New code uses `parseSingle()` / `parseMultiple()` (see Basic Usage) for typed value objects; call `->toArray()` on either result for the array form shown below. (`parse()` returns the same arrays, but is deprecated since v3.10 and removed in 5.0.)

```php
 $email = '"J Doe" <johndoe@xyz.com>';
 $result = (new Email\Parse())->parseSingle($email)->toArray();

 $result == array(
     'address' => '"J Doe" <johndoe@xyz.com>',
     'original_address' => '"J Doe" <johndoe@xyz.com>',
     'simple_address' => 'johndoe@xyz.com',
     'name' => '"J Doe"',
     'name_parsed' => 'J Doe',
     'local_part' => 'johndoe',
     'local_part_parsed' => 'johndoe',
     'domain_part' => 'xyz.com',
     'domain' => 'xyz.com',
     'domain_ascii' => null,
     'ip' => '',
     'invalid' => false,
     'invalid_reason' => null,
     'invalid_reason_code' => null,
     'comments' => [],
     'obs_route' => null,
     'domain_is_suspicious' => false);

 $emails = 'testing@[8.8.8.8] testing@xyz.com, "test.2"@xyz.com (comment)';
 $result = (new Email\Parse())->parseMultiple($emails)->toArray();
 $result == array(
     'success' => true,
     'reason' => null,
     'email_addresses' => array(
         array(
             'address' => 'testing@[8.8.8.8]',
             'original_address' => 'testing@[8.8.8.8]',
             'simple_address' => 'testing@[8.8.8.8]',
             'name' => '',
             'name_parsed' => '',
             'local_part' => 'testing',
             'local_part_parsed' => 'testing',
             'domain_part' => '[8.8.8.8]',
             'domain' => '',
             'domain_ascii' => null,
             'ip' => '8.8.8.8',
             'invalid' => false,
             'invalid_reason' => null,
             'invalid_reason_code' => null,
             'comments' => [],
             'obs_route' => null,
             'domain_is_suspicious' => false),
         array(
             'address' => 'testing@xyz.com',
             'original_address' => 'testing@xyz.com',
             'simple_address' => 'testing@xyz.com',
             'name' => '',
             'name_parsed' => '',
             'local_part' => 'testing',
             'local_part_parsed' => 'testing',
             'domain_part' => 'xyz.com',
             'domain' => 'xyz.com',
             'domain_ascii' => null,
             'ip' => '',
             'invalid' => false,
             'invalid_reason' => null,
             'invalid_reason_code' => null,
             'comments' => [],
             'obs_route' => null,
             'domain_is_suspicious' => false),
         array(
             'address' => '"test.2"@xyz.com',
             'original_address' => '"test.2"@xyz.com (comment)',
             'simple_address' => '"test.2"@xyz.com',
             'name' => '',
             'name_parsed' => '',
             'local_part' => '"test.2"',
             'local_part_parsed' => 'test.2',
             'domain_part' => 'xyz.com',
             'domain' => 'xyz.com',
             'domain_ascii' => null,
             'ip' => '',
             'invalid' => false,
             'invalid_reason' => null,
             'invalid_reason_code' => null,
             'comments' => ['comment'],
             'obs_route' => null,
             'domain_is_suspicious' => false)
     )
 );
```
