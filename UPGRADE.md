# Upgrade Guide

## v3.10 → v4.0

v4.0 is a **breaking-modernization** release. It parses as v3.10 does, with the same error codes and output shape, except that it rejects the addresses for which v3.10 raises a notice (see [below](#1-addresses-that-310-accepted-with-a-notice)). **Coming from v3.9 or earlier, read [v3.9 → v3.10](#v39--v310) first**; that release changed what the parser accepts. The other breaks are API cleanup: the long-deprecated mutating setters are gone, `ParseOptions` config is now fully immutable, two internal methods became `private`, `setLogger()` follows PSR-3 `LoggerAwareInterface`, and the typed entry points no longer route through `parse()`. The methods deprecated in v3.10 for removal in 5.0 still work and still raise their notice; the `ParseOptions` pass-through getters are newly deprecated (see *Deprecated* below).

For most callers the upgrade is a mechanical find-and-replace. If you only ever call `parseSingle()` / `parseMultiple()` / `parseStream()` and configure options with the constructor or `withX()` builders, **only the first change below can affect you.**

### Automated migration (Rector)

The mechanical call-site changes can be auto-fixed with the [Rector](https://getrector.com) config shipped in the package. Install Rector if you don't have it, then run the config against your source:

```bash
composer require --dev rector/rector
vendor/bin/rector process src --config vendor/mmucklo/email-parse/rector/upgrade-4.0.php --dry-run
```

Drop `--dry-run` to apply, then **review the diff and commit** (Rector never runs on its own — it's opt-in, and a dependency update will not modify your code). It rewrites:

- `Parse::getInstance()` → `new Parse()`
- `$options->getBannedChars()` (and the other four pass-through getters, including nullsafe `$options?->getX()`) → the `public readonly` property read
- `$options->setBannedChars($v)` (and `setSeparators` / `setUseWhitespaceAsSeparator` / `setLengthLimits`) → `$options = $options->withX($v)` — **only where `$options` is provably the sole holder**: it was created in the same scope (`new ParseOptions(...)`, a `ParseOptions::rfc*()` preset, or a `withX()` chain) and has not yet been passed anywhere, copied, or captured. A `$this->options->setX($v)` call on the object's own property becomes `$this->options = $this->options->withX($v)`.

Where the receiver is shared — a parameter, a `$parser->getOptions()` result, or a variable that was already handed to `new Parse(null, $o)` — a local reassignment would silently stop affecting the other holder, so Rector **leaves the call in place** (it fails loudly on 4.0, since the setter no longer exists) and inserts a `// TODO email-parse 4.0:` comment above it explaining the manual fix: build the configured `ParseOptions` where it is created and pass it in.

It deliberately leaves the other **semantic** changes for you to do by hand (they can't be rewritten safely): the `parse()` → `parseSingle()`/`parseMultiple()` migration (the return *shape* changes from array to object), `setMaxLocalPartLength()` etc. (rebuild a `LengthLimits`), `setOptions()` → constructor, and chained `setLogger()`. Those are covered below.

### Breaking Changes

#### 1. Addresses that 3.10 accepted with a notice

| Input | Rejected under | To accept it | Error code |
|---|---|---|---|
| `user@münchen.de` | `rfc5321()`, `rfc5322()`, `rfc2822()` | `->withAllowUtf8Domain(true)`, or `rfc6531()` | `Utf8NotAllowedInDomain` |
| `user@example.com.` | `rfc5321()`, `rfc5322()`, `rfc6531()` | `->withRejectTrailingDot(false)` | `TrailingDotNotAllowed` |
| `John j@example.com` | `rfc5321()`, `rfc5322()`, `rfc6531()` | `->withAllowNameWithoutAngleAddr(true)` | `NameWithoutAngleAddr` |
| `"a".b@example.com` | `rfc5321()`, `rfc6531()`, and with `validateQuotedContent` on | `->withAllowObsLocalPart(true)`, which also accepts dots anywhere in the local part | `ObsLocalPartNotAllowed` |
| `a@example.com text` in `parseSingle()` | any options | `->withAllowTextAfterAddress(true)` | `TextAfterAddress` |

If 3.10 raises none of these notices for your input, or you set the options there, nothing changes. Rector cannot rewrite this: it depends on the input.

#### 2. `ParseOptions` mutating setters removed

The seven setters that were `@deprecated` since v3.0 are removed. `ParseOptions` is now a fully immutable value object: every property is `readonly`, and you configure a new instance via the constructor or the `withX()` fluent builders.

The one behavioral difference to watch: `withX()` returns a **new** instance, so you must **reassign** — the old setters mutated in place.

| Removed setter | Replacement |
|---|---|
| `$o->setBannedChars($a)` | `$o = $o->withBannedChars($a)` |
| `$o->setSeparators($a)` | `$o = $o->withSeparators($a)` |
| `$o->setUseWhitespaceAsSeparator($b)` | `$o = $o->withUseWhitespaceAsSeparator($b)` |
| `$o->setLengthLimits($l)` | `$o = $o->withLengthLimits($l)` |
| `$o->setMaxLocalPartLength($n)` | `$o = $o->withLengthLimits(new LengthLimits($n, $o->getMaxTotalLength(), $o->getMaxDomainLabelLength()))` |
| `$o->setMaxTotalLength($n)` | `$o = $o->withLengthLimits(new LengthLimits($o->getMaxLocalPartLength(), $n, $o->getMaxDomainLabelLength()))` |
| `$o->setMaxDomainLabelLength($n)` | `$o = $o->withLengthLimits(new LengthLimits($o->getMaxLocalPartLength(), $o->getMaxTotalLength(), $n))` |

```php
// Before (v3.x)
$options = new ParseOptions();
$options->setBannedChars(['%', '!']);
$options->setSeparators([',', ';']);

// After (v4.0) — reassign; each withX() returns a new instance
$options = (new ParseOptions())
    ->withBannedChars(['%', '!'])
    ->withSeparators([',', ';']);
```

The state fields are now readable directly as `public readonly` properties (`$options->bannedChars`, `$options->separators`, `$options->lengthLimits`, …). The pass-through `getX()` accessors still work but are deprecated in favour of the properties (see *Deprecated #3*); `getMaxLocalPartLength()` / `getMaxTotalLength()` / `getMaxDomainLabelLength()` are unchanged.

#### 3. `Parse::validateLocalPart()` and `validateDomainName()` are now `private`

These took the parser's internal accumulator and were never a documented extension point. If you subclassed `Parse` to override either, move that logic to `ParseOptions` configuration (rule properties, or the `withLocalPartNormalizer()` callback). `validateLocalPart()`'s brief `array`-signature deprecation window in 3.9 is now closed.

#### 4. `Parse::setLogger()` returns `void`

`Parse` now implements `Psr\Log\LoggerAwareInterface`, so `setLogger()` returns `void` instead of `$this`. This is the standard PSR-3 pattern (DI containers can auto-inject the logger). Only affects you if you *chained* on it:

```php
// Before (chained)
$parser->setLogger($logger)->parseSingle($email);

// After — two statements
$parser->setLogger($logger);
$parser->parseSingle($email);

// Or inject at construction (preferred)
$parser = new Parse($logger, $options);
```

#### 5. Subclass overrides of `parse()` no longer affect the typed methods

In 3.x, `parseSingle()`, `parseMultiple()` and `parseStream()` all dispatched through the public `parse()`, so a subclass that overrode `parse()` (say, to pre-process input) sat on every code path. In 4.0 the parser core lives in a private `parseInternal()`; the typed methods call it directly and the deprecated `parse()` is a thin shim beside them. An override of `parse()` therefore only sees callers of `parse()` itself:

```
3.x   parseSingle()/parseMultiple()/parseStream()  ─►  parse()  ─►  core
4.0   parseSingle()/parseMultiple()/parseStream()  ─►  parseInternal()  ─►  core
      parse() [deprecated]                          ─►  parseInternal()
```

Overriding the entry point was never a documented extension point. If you did it to rewrite input, do the rewrite before calling the parser; if you did it to post-process results, wrap the typed result instead. (`Parse` remains non-final so PSR-3 logger injection and decoration keep working.)

### Deprecated (Still Functional)

Everything in this section keeps working for the whole 4.x line and is removed in **5.0**. Each call now emits a runtime `E_USER_DEPRECATED` notice via `trigger_deprecation()` (from `symfony/deprecation-contracts`), so tools such as `symfony/phpunit-bridge` will list the exact call-sites; the shipped Rector config (above) fixes most of them.

#### 1. `Parse::parse()`

The polymorphic `$multiple`-boolean, array-returning method is deprecated in favor of the typed API:

```php
// Before
$batch = $parser->parse($input, true);   // ['success' => bool, 'reason' => ?string, 'email_addresses' => [...]]
$row   = $parser->parse($input, false);  // single address array

// After
$result = $parser->parseMultiple($input);   // ParseResult (typed)
$addr   = $parser->parseSingle($input);      // ParsedEmailAddress (typed)

// Need the legacy array shape? ->toArray() reproduces it exactly, envelope included:
$batch = $parser->parseMultiple($input)->toArray();   // same success/reason/email_addresses keys
$row   = $parser->parseSingle($input)->toArray();
```

#### 2. `Parse::getInstance()`

The default-options singleton is deprecated — it carries process-global state and is pinned to the LEGACY preset (permissive v2.x behavior). Instantiate explicitly, which also lets you pass a logger and custom options:

```php
// Before
$parser = Parse::getInstance();

// After
$parser = new Parse();                        // default options
$parser = new Parse(null, ParseOptions::rfc5322());  // configured
```

#### 3. `ParseOptions` pass-through getters

Now that the state fields are `public readonly`, `getBannedChars()`, `getSeparators()`, `getUseWhitespaceAsSeparator()`, `getLengthLimits()`, and `getAllowedWhitespace()` just duplicate the properties and are deprecated — read the property instead. (`getMaxLocalPartLength()` etc. are **not** deprecated; they read into `$lengthLimits`.)

```php
$options->getBannedChars();   // →  $options->bannedChars
$options->getLengthLimits();  // →  $options->lengthLimits
```

#### 4. `Parse::setOptions()`

Deprecated — a parser's configuration should be fixed for the life of the instance (mutating it on a shared parser is a footgun). Pass options to the constructor instead:

```php
// Before
$parser->setOptions(ParseOptions::rfc5322());
// After
$parser = new Parse(null, ParseOptions::rfc5322());
```

### Internal Changes (No Action Needed)

These are implementation details behind `@internal` and do not affect callers: the `Parse::STATE_*` constants became a `ParserState` enum, and the internal `ParseContext` accumulator was modernized (camelCase fields, readonly input snapshot/config). They are listed only for completeness — if your code reached into these, it was relying on unsupported internals.

### Minimum Requirements (Unchanged)

PHP **8.1+**, with the `mbstring` and `intl` extensions.

## v3.9 → v3.10

v3.10 fixes parser bugs and turns on runtime deprecation notices ahead of 4.0. Public signatures are unchanged.

### Behavior changes

- **`allowQuotedString` and `allowDomainLiteral` are enforced.** They had no effect. Both are on in every preset, so this concerns you only if you turned one off.
- **A `>` with no `<` is rejected on every preset** (`a@example.com>` is `UnmatchedClosingAngle`).
- **A comment inside a domain label is rejected** (`user@goo(x)gle.com` is `AtextAfterComment`; it was read as `user@google.com`). Comments next to a dot, before or after the domain still parse, and `a@ (c)b.co` and `<a (c)@b.co>` now do too.
- **Whitespace after a domain ends it, with `useWhitespaceAsSeparator: false` too.** `a@bank.com .evil.org` was read as `a@bank.com.evil.org`; it is now rejected.
- **Lists recover differently after a bad entry.** `foo,a@b.com` gives two entries (it was one, `fooa@b.com`), and `a@b.com,,c@d.com` gives two valid addresses: an empty element is skipped. Separators inside a quoted string or comment no longer split a bad entry, so text from inside quotes is never returned as an address; a quote that is never closed is an ordinary character (`"a@x.com, b@x.com` gives one bad entry and `b@x.com`), but an unclosed comment takes the rest of the list with it, reported as one invalid entry. Separators inside a closed `[…]` do not split it either, unless `->withSeparatorEndsDomainLiteral(true)` is set. Input that produced no entry (`@b.com`, `John `) now gives an invalid one.
- **A line break is rejected in names, quoted strings and comments** (`InvalidDisplayNamePhrase`, `InvalidCharInQuotedString`, `ControlCharInComment`), and in text after an address (`WhitespaceInAddress`), since it could inject a header line. This holds for every preset and no option allows it; `new ParseOptions()` and `rfc2822()` accepted it in quotes and comments. A header fold (CRLF followed by a space or tab) is removed instead: `"John\r\n Doe" <j@x.com>` has the name `John Doe`. To patch accidental ones instead, use `->withLineBreakReplacement(' ')` or `('')`; see the [cookbook](docs/cookbook.md#patch-accidental-line-breaks).
- **Input that is not valid UTF-8 is rejected** (`InvalidUtf8Encoding`) on every preset. Convert it first: `mb_convert_encoding($email, 'UTF-8', 'ISO-8859-1')`. Naming the encoding in the second argument works too, but the output stays in that encoding, and local parts and domains must then be ASCII.
- **`address` and `name` are quoted when any word of the name was quoted** and the name needs it: `"Doe, J" Jr <a@b.com>` renders as `"Doe, J Jr" <a@b.com>`.
- **`parseMultiple()->reason` is singular for one invalid address** (`Invalid email address`), and `parseMultiple(',')->success` is `false`.
- **`rfc6531()` accepts all visible UTF-8 in local parts**, such as combining marks and emoji, and the joiners U+200C and U+200D, and NFC-normalizes quoted local parts.
- **Malformed inputs that were accepted are now rejected:** an unterminated angle-addr (`<a@example.com`), an atom directly before a quoted word in a local part (`a"b"@example.com`, which parsed as `ab@example.com`), and a leading or trailing dot next to a quoted word (`."x"@…`, `"x".@…` in the dot-atom presets).
- **A source route must be well formed** (RFC 5322 §4.4) where `allowObsRoute` is on, as in `rfc5322()` and `rfc2822()`. `<@:a@b.co>` and `<@x.com@y.com:a@b.com>` were accepted and are now `DomainInvalid`.
- **With `allowDomainLiteral` off, a bare IP address is rejected too** (`user@192.0.2.1` is `DomainLiteralNotAllowed`). No preset turns it off.
- **`ß`, `ς` and the zero-width joiners always encode by IDNA2008.** Without `ext-intl`, or with an old ICU, `straße.de` could become `strasse.de`; it is now `xn--strae-oqa.de`. Compare stored `domain_ascii` values if this applies to you.
- **`setOptions()` in a `localPartNormalizer` callback applies to the next parse**, not to the rest of the running one.
- **The message for a long domain label changed** from "must be less than 63 octets" to "must not be longer than 63 octets". Match on `invalid_reason_code`, not on the text.
- **IPv4-compatible IPv6 addresses are not in the global range** (`user@[IPv6:::7f00:1]` is `Ipv6NotInGlobalRange`): they hide an IPv4 address such as 127.0.0.1, and RFC 4291 §2.5.5.1 deprecates them. `->withValidateIpGlobalRange(false)` accepts them.
- **New dependency:** `symfony/deprecation-contracts`. Composer installs it.
- **Outputs that were wrong are now correct:** `0@example.com` and other `"0"` components parse; `canonical()` no longer changes the mailbox for quoted-pairs; `Name <a."b c"@example.com>` keeps the `a.` word; `J"oe" <a@b.com>` yields the display name `Joe`.

### Addresses that 4.0 rejects

3.10 accepts these as 3.9 did, and raises an `E_USER_DEPRECATED` notice, once per rule and parse, when one of them is valid otherwise. 4.0 rejects them.

| Input | Under | To accept it, in 3.10 and 4.0 | Error code in 4.0 |
|---|---|---|---|
| `user@münchen.de` | `rfc5321()`, `rfc5322()`, `rfc2822()` | `->withAllowUtf8Domain(true)`, or `rfc6531()` | `Utf8NotAllowedInDomain` |
| `user@example.com.` | `rfc5321()`, `rfc5322()`, `rfc6531()` | `->withRejectTrailingDot(false)` | `TrailingDotNotAllowed` |
| `John j@example.com` | `rfc5321()`, `rfc5322()`, `rfc6531()` | `->withAllowNameWithoutAngleAddr(true)` | `NameWithoutAngleAddr` |
| `"a".b@example.com` | `rfc5321()`, `rfc6531()`, and with `validateQuotedContent` on | `->withAllowObsLocalPart(true)`, which also accepts dots anywhere in the local part | `ObsLocalPartNotAllowed` |
| `a@example.com text` in `parseSingle()` | any options | `->withAllowTextAfterAddress(true)` | `TextAfterAddress` |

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
$addr = $parser->parseSingle('user@bücher.de');
$addr->domain;       // 'bücher.de'
$addr->domainAscii;  // 'xn--bcher-kva.de' (when includeDomainAscii=true), else null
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
