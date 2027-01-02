# Upgrade Guide

## v3.9 → v3.10

v3.10 fixes parser bugs and turns on runtime deprecation notices ahead of 4.0. Public signatures are unchanged.

### Behavior changes

- **`allowQuotedString` and `allowDomainLiteral` are enforced.** They had no effect. Both are on in every preset, so this concerns you only if you turned one off.
- **A `>` with no `<` is rejected on every preset** (`a@example.com>` is `UnmatchedClosingAngle`).
- **A comment inside a domain label is rejected** (`user@goo(x)gle.com` is `AtextAfterComment()`; it was read as `user@google.com`). Comments next to a dot, before or after the domain still parse, and `a@ (c)b.co` and `<a (c)@b.co>` now do too.
- **Whitespace after a domain ends it, with `useWhitespaceAsSeparator: false` too.** `a@bank.com .evil.org` was read as `a@bank.com.evil.org`; it is now rejected.
- **Lists recover differently after a bad entry.** `foo,a@b.com` gives two entries (it was one, `fooa@b.com`), and `a@b.com,,c@d.com` gives two valid addresses: an empty element is skipped. Separators inside a quoted string or comment no longer split a bad entry, so text from inside quotes is never returned as an address; a quote that is never closed is an ordinary character (`"a@x.com, b@x.com` gives one bad entry and `b@x.com`), but an unclosed comment takes the rest of the list with it, reported as one invalid entry. Separators inside a closed `[…]` do not split it either, unless `->withSeparatorEndsDomainLiteral(true)` is set. Input that produced no entry (`@b.com`, `John `) now gives an invalid one.
- **A line break is rejected in names, quoted strings and comments** (`InvalidDisplayNamePhrase()`, `InvalidCharInQuotedString()`, `ControlCharInComment()`), and in text after an address (`WhitespaceInAddress()`), since it could inject a header line. This holds for every preset and no option allows it; `new ParseOptions()` and `rfc2822()` accepted it in quotes and comments. A header fold (CRLF followed by a space or tab) is removed instead: `"John\r\n Doe" <j@x.com>` has the name `John Doe`. To patch accidental ones instead, use `->withLineBreakReplacement(' ')` or `('')`; see the [cookbook](docs/cookbook.md#patch-accidental-line-breaks).
- **Input that is not valid UTF-8 is rejected** (`InvalidUtf8Encoding()`) on every preset. Convert it first: `mb_convert_encoding($email, 'UTF-8', 'ISO-8859-1')`. Naming the encoding in the second argument works too, but the output stays in that encoding, and local parts and domains must then be ASCII.
- **`address` and `name` are quoted when any word of the name was quoted** and the name needs it: `"Doe, J" Jr <a@b.com>` renders as `"Doe, J Jr" <a@b.com>`.
- **`parseMultiple()->reason` is singular for one invalid address** (`Invalid email address`), and `parseMultiple(',')->success` is `false`.
- **`rfc6531()` accepts all visible UTF-8 in local parts**, such as combining marks and emoji, and the joiners U+200C and U+200D, and NFC-normalizes quoted local parts.
- **Malformed inputs that were accepted are now rejected:** an unterminated angle-addr (`<a@example.com`), an atom directly before a quoted word in a local part (`a"b"@example.com`, which parsed as `ab@example.com`), and a leading or trailing dot next to a quoted word (`."x"@…`, `"x".@…` in the dot-atom presets).
- **A source route must be well formed** (RFC 5322 §4.4) where `allowObsRoute` is on, as in `rfc5322()` and `rfc2822()`. `<@:a@b.co>` and `<@x.com@y.com:a@b.com>` were accepted and are now `DomainInvalid()`.
- **With `allowDomainLiteral` off, a bare IP address is rejected too** (`user@192.0.2.1` is `DomainLiteralNotAllowed()`). No preset turns it off.
- **`ß`, `ς` and the zero-width joiners always encode by IDNA2008.** Without `ext-intl`, or with an old ICU, `straße.de` could become `strasse.de`; it is now `xn--strae-oqa.de`. Compare stored `domain_ascii` values if this applies to you.
- **`setOptions()` in a `localPartNormalizer` callback applies to the next parse**, not to the rest of the running one.
- **The message for a long domain label changed** from "must be less than 63 octets" to "must not be longer than 63 octets". Match on `invalid_reason_code`, not on the text.
- **IPv4-compatible IPv6 addresses are not in the global range** (`user@[IPv6:::7f00:1]` is `Ipv6NotInGlobalRange()`): they hide an IPv4 address such as 127.0.0.1, and RFC 4291 §2.5.5.1 deprecates them. `->withValidateIpGlobalRange(false)` accepts them.
- **New dependency:** `symfony/deprecation-contracts`. Composer installs it.
- **Outputs that were wrong are now correct:** `0@example.com` and other `"0"` components parse; `canonical()` no longer changes the mailbox for quoted-pairs; `Name <a."b c"@example.com>` keeps the `a.` word; `J"oe" <a@b.com>` yields the display name `Joe`.

### Addresses that 4.0 rejects

3.10 accepts these as 3.9 did, and raises an `E_USER_DEPRECATED` notice, once per rule and parse, when one of them is valid otherwise. 4.0 rejects them.

| Input | Under | To accept it, in 3.10 and 4.0 | Error code in 4.0 |
|---|---|---|---|
| `user@münchen.de` | `rfc5321()`, `rfc5322()`, `rfc2822()` | `->withAllowUtf8Domain(true)`, or `rfc6531()` | `Utf8NotAllowedInDomain()` |
| `user@example.com.` | `rfc5321()`, `rfc5322()`, `rfc6531()` | `->withRejectTrailingDot(false)` | `TrailingDotNotAllowed()` |
| `John j@example.com` | `rfc5321()`, `rfc5322()`, `rfc6531()` | `->withAllowNameWithoutAngleAddr(true)` | `NameWithoutAngleAddr()` |
| `"a".b@example.com` | `rfc5321()`, `rfc6531()`, and with `validateQuotedContent` on | `->withAllowObsLocalPart(true)`, which also accepts dots anywhere in the local part | `ObsLocalPartNotAllowed()` |
| `a@example.com text` in `parseSingle()` | any options | `->withAllowTextAfterAddress(true)` | `TextAfterAddress()` |

The opposite value (`->withAllowUtf8Domain(false)`, `->withRejectTrailingDot(true)`, …) rejects the address now, as 4.0 does. Once you have called the option, with either value, its notice is gone.

To get the 4.0 behavior in full:

```php
$options = ParseOptions::rfc5322()
    ->withAllowUtf8Domain(false)
    ->withRejectTrailingDot(true)
    ->withAllowNameWithoutAngleAddr(false)
    ->withAllowTextAfterAddress(false);
```

These notices depend on the input, so they can first appear in production. If your error handler turns deprecations into exceptions, set the options before you upgrade: the exception replaces the result.

### Deprecations (runtime notices)

Every item below raises an `E_USER_DEPRECATED` notice, except chaining on `setLogger()`, which the library cannot detect. Run your test suite with deprecations visible (for example with `symfony/phpunit-bridge`); when it is clean, and nothing chains on `setLogger()`, the code is ready for 4.0.

| Deprecated | Replacement | Removed |
|---|---|---|
| `$o->setBannedChars($a)` (and the other six setters) | `$o = $o->withBannedChars($a)`; for the `setMax*Length()` setters, `withLengthLimits(new LengthLimits(...))` | 4.0 |
| Overriding `validateLocalPart()` / `validateDomainName()` | `ParseOptions` rules or `withLocalPartNormalizer()` | 4.0 (become `private`) |
| Overriding `parse()` | Pre-process input before calling the parser, or wrap the typed result | 4.0 (typed methods stop calling it) |
| `$parser->setLogger($l)->…` | Two statements; `setLogger()` returns `void` in 4.0 | 4.0 |
| `$parser->parse($s, $multiple)` | `parseSingle()` / `parseMultiple()` / `parseStream()`, plus `->toArray()` for the array | 5.0 |
| `Parse::getInstance()` | `new Parse($logger, $options)` | 5.0 |
| `$parser->setOptions($o)` | `new Parse($logger, $o)` | 5.0 |

Notices from overrides are raised once per subclass, when it is first constructed. `parseSingle()`, `parseMultiple()` and `parseStream()` call `parse()` internally in 3.x, but that internal call does not raise the `parse()` notice.

## v3.2 → v3.3

v3.3 is fully additive — no breaking changes, no behavior changes for existing callers. Everything listed here is opt-in.

### Additions

- **Serialization**: `ParsedEmailAddress::toArray()`, `ParsedEmailAddress::toJson()`, and the corresponding methods on `ParseResult`. Use these to round-trip typed objects back to the legacy array shape or emit JSON:
  ```php
  $result = $parser->parseSingle('user@example.com');
  $result->toArray();   // legacy array shape
  $result->toJson();    // JSON string; ParseErrorCode serializes to its backing value
  ```
- **`implements \Stringable`** on `ParsedEmailAddress` — `(string) $parsed` returns `simpleAddress` for valid addresses, empty string otherwise. Lets a parsed address drop into string contexts (logging, templating, concatenation).
- **`ParsedEmailAddress::canonical()`** — minimal-quoting RFC 5322 display form. Drops unnecessary quotes that the `$address` field may preserve from the input; adds quotes only when §3.2.4 / §3.2.5 require them.
- **Local-part normalizer callback** — configure with `withLocalPartNormalizer(fn(string $local, string $domain): string)`. Invoked only after successful validation; the returned string replaces `local_part_parsed`. `originalAddress` still preserves the verbatim input. Example (Gmail):
  ```php
  $opts = ParseOptions::rfc5322()->withLocalPartNormalizer(
      fn (string $local, string $domain): string =>
          $domain === 'gmail.com'
              ? ($plus = strpos(str_replace('.', '', $local), '+')) === false
                  ? str_replace('.', '', $local)
                  : substr(str_replace('.', '', $local), 0, $plus)
              : $local,
  );
  ```

### Minimum Requirements (Unchanged)

PHP `^8.1`, `ext-mbstring`, `ext-intl`.

## v3.1 → v3.2

v3.2 is fully additive — no breaking changes. Two behavior changes are worth noting for callers who depended on them:

### Behavior Changes (Tolerance Expansions)

**CFWS around `@` and inside `<…>` is now accepted.** The v3.1 parser rejected these inputs as "Email address contains whitespace"; v3.2 treats them as RFC 5322 §3.2.2 folding whitespace:

```php
// All of these now parse successfully (v3.2+):
'local @domain.com'          // trailing CFWS on local-part
'local@ domain.com'          // leading CFWS on domain
'local @ domain.com'         // both
'<  local@domain.com  >'     // inside angle-addr
'<local @ domain.com>'       // both, inside angle-addr
"local\n\t@domain.com"       // folded whitespace
```

If your code validated that addresses are "tight" (no whitespace), re-check with the v3.2 definition — these now register as `invalid=false`.

**Obs-route `<@host:addr>` is accepted in `rfc5322()` and `rfc2822()` presets.** Previously rejected as "Invalid character in domain"; now recognized, stripped, and the real addr-spec is exposed. The captured route is available as `$parsed->obsRoute`. Disabled in `rfc5321()` and legacy defaults — no change there. To opt out, call `->withAllowObsRoute(false)` on the preset.

### Additions (Non-Breaking)

- **`Parse::parseStream(iterable, string): Generator`** — lazy batch parsing. Use it for large inputs where holding every `ParsedEmailAddress` in memory is undesirable.
- **`ValidationSeverity` enum** — `Critical` / `Warning` / `Info`. Access via `$parsed->invalidSeverity()` or `$errorCode->severity()`. Use it to distinguish "unparseable" from "policy-rejected but well-formed":
  ```php
  if ($parsed->invalid && $parsed->invalidSeverity() === ValidationSeverity::Warning) {
      // Well-formed address rejected by a configured rule (UTF-8, FQDN, IP range, length).
      // Safe to accept in non-SMTP contexts if desired.
  }
  ```
- **`ParsedEmailAddress::$obsRoute`** — captured obs-route prefix (e.g. `@hostA,@hostB`) when one was stripped. `null` for normal addresses.
- **`ParseOptions::$allowObsRoute`** (readonly) + `withAllowObsRoute()` builder.

### Minimum Requirements (Unchanged)

PHP `^8.1`, `ext-mbstring`, `ext-intl`.

## v3.0 → v3.1

v3.1 is additive with one hard cutover: the 15 `ParseOptions` rule properties are now `readonly`. Factory presets and the deprecated setters still work. Everything else is new and non-breaking.

### Breaking Change

**`ParseOptions` rule properties are now readonly.** Direct assignment raises `Error`.

```php
// v3.0 — worked
$options = ParseOptions::rfc5322();
$options->requireFqdn = false;

// v3.1 — throws Error
$options = ParseOptions::rfc5322();
$options->requireFqdn = false;  // Error: Cannot modify readonly property

// v3.1 migration — fluent builder returns a new instance
$options = ParseOptions::rfc5322()->withRequireFqdn(false);
```

There is a `withX()` builder for each of the 15 rule properties plus the 4 state fields (`withBannedChars`, `withSeparators`, `withUseWhitespaceAsSeparator`, `withLengthLimits`). Builders can be chained; each returns a new immutable instance with a single field replaced.

### Additions (Non-Breaking)

- **Typed output**: `Parse::parseSingle()` and `Parse::parseMultiple()` return `ParsedEmailAddress` / `ParseResult` value objects with readonly properties. The existing `parse()` method still returns arrays.
- **Structured error codes**: every parsed-address entry now includes `invalid_reason_code: ?ParseErrorCode` alongside the existing `invalid_reason` string. Match codes instead of error text:
  ```php
  if ($result->invalidReasonCode === ParseErrorCode::MultipleAtSymbols) { … }
  ```
- **New rules**: `validateDisplayNamePhrase` (RFC 5322 §3.2.5) and `strictIdna` (RFC 5891/5892/5893). `strictIdna` is enabled by default in `ParseOptions::rfc6531()`.

## v2.x → v3.0

v3.0 introduces configurable RFC compliance presets, immutable length limits, and stricter validation rules. The default behavior of `new ParseOptions()` is preserved for backward compatibility, but a few public APIs have been removed or renamed. This guide lists every observable change.

### Breaking Changes

#### 1. `LengthLimits` getters and setters removed

The six getter/setter methods on `LengthLimits` were removed when the class was refactored to an immutable value object using PHP 8.1 readonly constructor promotion.

**Removed methods:**
- `LengthLimits::getMaxLocalPartLength(): int`
- `LengthLimits::setMaxLocalPartLength(int): void`
- `LengthLimits::getMaxTotalLength(): int`
- `LengthLimits::setMaxTotalLength(int): void`
- `LengthLimits::getMaxDomainLabelLength(): int`
- `LengthLimits::setMaxDomainLabelLength(int): void`

**Migration — reading values:** Use direct readonly property access.

```php
// v2.x
$max = $limits->getMaxLocalPartLength();

// v3.0
$max = $limits->maxLocalPartLength;
```

**Migration — changing values:** `LengthLimits` is now immutable. Construct a new instance instead of mutating.

```php
// v2.x
$limits->setMaxLocalPartLength(100);

// v3.0
$limits = new LengthLimits(
    maxLocalPartLength: 100,
    maxTotalLength: $limits->maxTotalLength,
    maxDomainLabelLength: $limits->maxDomainLabelLength,
);
$options->setLengthLimits($limits); // deprecated but still works
// or pass to ParseOptions constructor:
$options = new ParseOptions([], [','], true, $limits);
```

The equivalent `setMaxLocalPartLength()` / `setMaxTotalLength()` / `setMaxDomainLabelLength()` methods on **`ParseOptions`** are still present but now `@deprecated`. They construct a new `LengthLimits` internally each call. They will be removed in v4.0.

#### 2. Error message wording changes

If your code matches against the exact text of `invalid_reason` strings (not recommended, but possible), the following messages changed:

| v2.x | v3.0 |
|------|------|
| `... per RFC erratum 1690` | `... per RFC 3696 EID 1690` |
| `Email Address contains whitespace` | `Email address contains whitespace` |
| `... in the beginning of an email addresses ...` | `... at the beginning of an email address ...` |

Recommended: match on the `invalid` boolean, not error text. Since v3.1, `invalid_reason_code` holds a `ParseErrorCode`.

### Additive Changes (Non-Breaking)

#### New output field: `domain_ascii`

Each parsed address now includes a `domain_ascii` field. It is `null` unless `ParseOptions::$includeDomainAscii` is `true` (the default in the `rfc6531()` preset only). Existing code that reads other fields is unaffected.

```php
$result = $parser->parse('user@bücher.de', false);
$result['domain'];       // 'bücher.de'
$result['domain_ascii']; // 'xn--bcher-kva.de' (when includeDomainAscii=true), else null
```

#### New factory presets on `ParseOptions`

```php
ParseOptions::rfc5321()  // strict ASCII SMTP Mailbox
ParseOptions::rfc6531()  // full UTF-8 with NFC normalization
ParseOptions::rfc5322()  // recommended: RFC 5322 addr-spec
ParseOptions::rfc2822()  // maximum compatibility
new ParseOptions()       // legacy v2.x behavior (default)
```

The default constructor `new ParseOptions()` preserves v2.x parser behavior — UTF-8 in local-part, no obs-local-part rejection, no C0 control rejection, IP global-range validation enabled, RFC 5321 length limits enforced. **Existing callers do not need to change anything.**

#### New configurable rule properties on `ParseOptions`

15 public boolean properties expose previously hard-coded behavior. See README.md "Available Rule Properties" for the full table. Setting these on a default-constructed `ParseOptions` opts into stricter behavior incrementally without adopting a full preset.

### Deprecated (Still Functional)

The following `ParseOptions` methods are now `@deprecated v3.0` and will be removed in v4.0. They remain fully functional in v3.x:

- `setBannedChars(array)` — pass to constructor instead
- `setSeparators(array)` — pass to constructor instead
- `setUseWhitespaceAsSeparator(bool)` — pass to constructor instead
- `setLengthLimits(LengthLimits)` — pass to constructor instead
- `setMaxLocalPartLength(int)` — construct a new `LengthLimits`
- `setMaxTotalLength(int)` — construct a new `LengthLimits`
- `setMaxDomainLabelLength(int)` — construct a new `LengthLimits`

Suppress deprecation notices by migrating to constructor parameters or factory presets.

### Bug Fixes Visible to Callers

Several latent bugs from v2.x were fixed in v3.0. These may change validation outcomes for previously-misclassified inputs:

| Input | v2.x result | v3.0 result | Reason |
|-------|-------------|-------------|--------|
| Backslash-escaped quotes (`"a\"b"@x.com`) | invalid | valid | Backslash count loop fixed |
| `é.cloître@x.com` (multiple non-ASCII) | reports `î` (last) | reports `é` (first) | First invalid char now preserved |
| Empty domain after `@` triggering punycode path | crash (`ValueError`) | clean rejection | Empty-string guard added |
| IP literal with `domain` field | `null` (type mismatch) | `''` | Type consistency |

If your code depended on any of these old behaviors, audit accordingly.

### Minimum Requirements (Unchanged)

- PHP `^8.1`
- `ext-mbstring`
- `ext-intl` (for NFC normalization and IDN domain conversion)
