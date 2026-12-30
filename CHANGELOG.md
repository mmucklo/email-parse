# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

Everything in 3.10.0 below is included: 4.0 parses exactly as 3.10 does.

### Added
- **Rector migration config** (`rector/upgrade-4.0.php`) that auto-fixes the mechanical 3.x → 4.0 call-site changes: `Parse::getInstance()` → `new Parse()`, `ParseOptions` pass-through getters → readonly-property reads, and the removed mutating setters → their `withX()` builders where the receiver is provably locally owned. Aliased receivers (parameters, `getOptions()` results, instances already passed to a parser) are left in place and annotated with a `TODO email-parse 4.0:` comment instead of being rewritten into a silently-diverging local reassignment. Opt-in (you run it and review the diff); see [UPGRADE.md](UPGRADE.md).

### Changed
- **`ParseOptions` state fields are now `public readonly`** — `bannedChars`, `separators`, `useWhitespaceAsSeparator`, `lengthLimits`, and `allowedWhitespace` are readable directly as properties (the pass-through `getX()` accessors still work but are deprecated, see below). Every `ParseOptions` property is now readonly; configure via the constructor or the `withX()` builders.
- **BREAKING: `Parse` now implements `Psr\Log\LoggerAwareInterface`, and `Parse::setLogger()` returns `void`** (was fluent, returned `Parse`). Standard PSR-3 logger injection; frameworks can auto-inject. If you chained on `setLogger()` (`$parser->setLogger($l)->…`), split it into two statements.

### Deprecated
- **`ParseOptions` pass-through getters** — `getBannedChars()`, `getSeparators()`, `getUseWhitespaceAsSeparator()`, `getLengthLimits()`, and `getAllowedWhitespace()` are deprecated; read the corresponding `public readonly` property instead (e.g. `$options->bannedChars`). They now duplicate the promoted properties. They raise a runtime `E_USER_DEPRECATED` notice. Removed in 5.0. The `getMax*Length()` helpers are **not** deprecated — they read into `$lengthLimits`.

`Parse::parse()`, `Parse::getInstance()` and `Parse::setOptions()` stay deprecated as of 3.10 and are removed in 5.0.

### Removed
- **BREAKING: the deprecated `ParseOptions` mutating setters** — `setBannedChars`, `setSeparators`, `setUseWhitespaceAsSeparator`, `setLengthLimits`, `setMaxLocalPartLength`, `setMaxTotalLength`, `setMaxDomainLabelLength` (deprecated since v3.0) are removed. Configure via the constructor or the `withX()` builders; the state fields are now `public readonly`.
- **BREAKING: subclass overrides of `Parse::parse()` no longer affect `parseSingle()` / `parseMultiple()` / `parseStream()`.** The typed methods now call a private `parseInternal()` directly; the deprecated `parse()` is a shim beside them rather than the trunk they route through. Overriding the entry point was never a documented extension point; pre-process input before calling the parser, or wrap the typed result. See UPGRADE.md.
- **BREAKING: `Parse::validateLocalPart()`** — the `@deprecated` (3.9) `array`-based method is removed; local-part validation is now a `private`, `ParseContext`-based method. **`Parse::validateDomainName()` is now `private`.** Both took the parser's internal accumulator and were never a supported extension point — customize validation via `ParseOptions`. Any subclass that overrode them must move to `ParseOptions`-based configuration.

## [3.10.0] - Unreleased

Correctness release driven by exhaustive bounded testing (every input up to a fixed length over representative character classes, checked against an RFC 5322 grammar oracle and round-trip invariants). **Heads-up:** a few malformed forms that were accepted are now rejected (see Changed and Fixed), the RFC presets now reject a trailing root-label dot, `rfc5321()`, `rfc5322()` and `rfc2822()` reject U-label domains, every preset rejects a `>` with no `<`, `rfc5321()` and `rfc6531()` reject a quoted word mixed with other words (`"a".b@x`), and those two and `rfc5322()` reject a display name without angle brackets (`John j@x.com`).

### Added
- `ParseOptions::$allowNameWithoutAngleAddr` (default `true`) with `withAllowNameWithoutAngleAddr()`, and `ParseErrorCode::NameWithoutAngleAddr` (severity Warning).
- `ParseOptions::$separatorEndsDomainLiteral` (default `false`) with `withSeparatorEndsDomainLiteral()`: whether a separator inside `[…]` ends a list entry that is already invalid. See Fixed.
- `ParseErrorCode::QuotedStringNotAllowed`, `DomainLiteralNotAllowed`, `Utf8NotAllowedInDomain` and `ObsLocalPartNotAllowed` (severity Warning), and `UnmatchedClosingAngle` (Critical), raised by the rules below.
- Coverage-guided fuzzing (`composer fuzz`, nikic/php-fuzzer). The target checks, for every input and preset, that the array, typed and stream APIs agree, that a reused parser keeps no state, that `simpleAddress` re-parses to itself, that `canonical()` re-parses to the same mailbox and is idempotent, the RFC 5321 length limits, that `address` keeps the mailbox and name, and that an address before or after the input survives it. `tests/FuzzRegressionTest.php` replays the seeds and every saved finding.
- `formal/lean/ParserModel.lean`: a Lean model of `parseSingle()` under `rfc5321()` for one ASCII address without CFWS or angle-addr. It proves, for inputs of any length, that every address the model accepts is an RFC 5321 §4.1.2 Mailbox, and gives the exact verdict for dot-string, quoted and address-literal forms. `tests/LeanModelDriftTest.php` replays the model's verdicts for 314,720 inputs against the parser, so the two cannot silently diverge.
- `formal/z3/`: a token-level Z3 model of `parseSingle()` under `rfc5322()`, covering display names, angle-addr, whitespace and comments. A search of every reachable state shows that, at any length, it accepts every non-obsolete RFC 5322 §3.4 mailbox and nothing outside the grammar with §4.4 obsolete forms. `tests/Z3ModelDriftTest.php` replays its verdicts for 111,110 inputs against the parser.
- `formal/klee/`: a byte-level C port of `parseSingle()` under `rfc5322()` for symbolic execution with KLEE, checking the verdict and `simpleAddress` against an RFC 5322 reference for every ASCII input of up to seven bytes.
- `formal/bounded/`: the exhaustive bounded check behind this release. It runs every input up to a fixed length over a small alphabet through every preset, checking the fuzz target's invariants and, for `rfc5321()` and `rfc5322()`, agreement with an addr-spec grammar oracle.

### Changed
- **The RFC presets reject a trailing root-label dot.** `rfc5321()`, `rfc5322()` and `rfc6531()` now set `rejectTrailingDot`: neither RFC 5321 §4.1.2 `Domain` nor RFC 5322 dot-atom allows `user@example.com.`, which was stripped and accepted. `new ParseOptions()` and `rfc2822()` are unchanged; `->withRejectTrailingDot(false)` restores the strip.
- **IDNA processing is nontransitional without `strictIdna` too.** `IDNA_DEFAULT` is transitional in `symfony/polyfill-intl-idn` and older ICU, so a domain with an IDNA2008 deviation character (`ß`, `ς`, ZWJ/ZWNJ) encoded differently depending on whether `ext-intl` was loaded (`straße.de` → `strasse.de` vs `xn--strae-oqa.de`). Both now give the IDNA2008 form.
- **`rfc5321()`, `rfc5322()` and `rfc6531()` reject a display name without angle brackets.** `John j@example.com` was read as name `John` plus an address, but RFC 5322 §3.4 name-addr requires `<…>`. Now `NameWithoutAngleAddr`. `rfc2822()` and `new ParseOptions()` are unchanged; `->withAllowNameWithoutAngleAddr(true)` restores the old behavior.

### Deprecated
Every deprecation now raises a runtime `E_USER_DEPRECATED` notice through `trigger_deprecation()` (new dependency: `symfony/deprecation-contracts`), so tools such as `symfony/phpunit-bridge` list the exact call sites. This covers everything 4.0 removes or changes, so a clean run on 3.10 means the code is ready for 4.0. See [UPGRADE.md](UPGRADE.md).
- **`ParseOptions` setters** (`setBannedChars`, `setSeparators`, `setUseWhitespaceAsSeparator`, `setLengthLimits`, `setMax*Length`): deprecated since 3.0, now with a runtime notice. Removed in 4.0.
- **Overriding `Parse::validateLocalPart()` or `Parse::validateDomainName()`**: both become `private` in 4.0 and overrides stop being called. An override is reported once per subclass, when it is constructed. Configure validation through `ParseOptions`.
- **Overriding `Parse::parse()`**: in 4.0 `parseSingle()`, `parseMultiple()` and `parseStream()` no longer call `parse()`, so an override stops applying to them. Reported once per subclass.
- **`Parse::parse()`**: use `parseSingle()` / `parseMultiple()` / `parseStream()`; `->toArray()` returns the same array. Calls made by the typed methods do not raise the notice. Removed in 5.0.
- **`Parse::getInstance()`**: use `new Parse($logger, $options)`. Removed in 5.0.
- **`Parse::setOptions()`**: pass options to the constructor. Removed in 5.0.
- **Chaining on `Parse::setLogger()`**: it returns `void` in 4.0 (`Psr\Log\LoggerAwareInterface`). This cannot raise a notice; split `$parser->setLogger($l)->…` into two statements.

### Fixed
Wrong or missing addresses:
- **Whitespace joined two pieces of text into another domain** with `useWhitespaceAsSeparator` off: `a@bank.com .evil.org` was accepted as `a@bank.com.evil.org`, and `<a@b.com>junk ` with the name `junk`. Whitespace now ends the domain (RFC 5322 §3.2.3).
- **A bad or empty list element took the next address with it.** `foo,a@b.com`, `a@b.com,,c@d.com`, `,a@b.com` and `a@@b.com , c@d.com` lost a valid address, and `original_address` could hold text that was not in the input. An element now ends at its separator, and empty elements are skipped (RFC 5322 §4.4).
- **Recovery after an error started inside quoted strings and comments**, so `J. "hi evil@e.com bye" <a@b.com>` returned `evil@e.com` as valid. Separators inside them are content (RFC 5322 §3.2.2, §3.2.4). The same goes for a broken source route: `<@a.com "x: evil@e.com y" <b@c.com>`.
- **Recovery after an error split domain literals**, so `a@b@[1,evil@e.com,2]` returned `evil@e.com` as valid. A separator inside `[…]` is content (RFC 5322 §3.4.1). A `[` with no `]` is not a literal, so a separator still ends that entry.
- **An unclosed source route swallowed the list.** With `allowObsRoute`, `<@x, a@b.com, c@d.com` was one invalid entry; the valid addresses after it are now returned (RFC 5322 §4.4).
- **A fold before the `.` of an obsolete local part ended it**, so `john\r\n .smith@example.com` was read as the name `john` and the address `.smith@example.com` (RFC 5322 §4.4).
- **A bare CR or LF in a display name was accepted when a comment followed it** (`a\n(c)b <x@y.com>`); it is now `InvalidDisplayNamePhrase`, as without the comment (RFC 5322 §2.2).
- **A source route could carry a UTF-8 domain with `allowUtf8Domain = false`** when domain literals holding `(` and `)` stood around it: `<@[(],@é,@[)]:a@b.co>`.
- **An IPv6 literal ending in an IPv4 address** was refused on PHP 8.2+ even when global: `[IPv6:2607:f8b0::1.2.3.4]` (RFC 5321 §4.1.3).
- **`address` and `canonical()` dropped quotes the parser needs**: around a leading `/` or `|`, and in `address` around a leading space or a banned character in the name. `canonical()` no longer adds quotes that push an address past 254 octets.
- **Folded headers were misread in lists.** `"a\r\n evil@y.co b" <c@d.co>` returned `evil@y.co` and lost `c@d.co`. CRLF before a space or tab is now removed in quoted strings, comments and names (RFC 5322 §2.2.3).
- **`address` lost the quotes of a name whose last word was unquoted.** `"ceo@bank.com" Bob <x@y.com>` rendered as `ceo@bank.com Bob <x@y.com>`, which parses as `ceo@bank.com`.
- **`rfc2822()` moved part of a local part into the name.** `john .smith@example.com` gave `.smith@example.com`; it is `john.smith@example.com` (RFC 5322 §4.4).
- **A truncated UTF-8 sequence swallowed the delimiter after it**, hiding a comma or closing quote, and malformed UTF-8 was accepted in quoted local parts, where it also hid C1 controls. Now `InvalidUtf8Encoding`.

Checks that could be bypassed:
- **Line breaks and controls in unquoted display names.** `X\r\nBcc: <a@b.com>` was accepted with the line break in `address`. Now `InvalidDisplayNamePhrase`; other controls follow `rejectC0Controls`.
- **Quadratic time on long whitespace runs.** 8,000 spaces took seconds; a run is now scanned once. Atoms are read in one step instead of character by character, so plain addresses and lists parse about 10% faster than before despite the added checks.
- **The global-range IP check** missed full-width digits and dots (`a@１２７.0.0.1`), a trailing dot (`a@127.0.0.1.`) and, on PHP 8.1, documentation, shared and IPv4-mapped ranges.
- **`validateDisplayNamePhrase`** checked only the last word of a name; `a: "b" <x@y.com>` passed and `"A, B" C <x@y.com>` failed.
- **`" " a@b.com`** slipped past the angle-bracket rule, and a name or comment hid a leading `/` or `|`.
- **A `localPartNormalizer` callback** could change the options of the running parse, was called on text `parseSingle()` ignores, and could call the deprecated `parse()` without a notice.

Rendering, fields and rarer syntax:
- `canonical()` no longer adds a backslash to `"a\"b" c`, leaves a line feed outside quotes, or quotes a local part past 64 octets; `address` keeps the name `0` and never has an unterminated quote (`"a\ " <a@b.com>`).
- A comment between two words of a name separates them (`John (c)Smith` is `John Smith`), and one before a name leaves no space.
- `"John"Doe <a@b.com>` is accepted, as `John"Doe" <a@b.com>` was (RFC 5322 §3.2.5).
- `a.(c)b@c.com`, `"".a@c.com` and `a.""@c.com` are accepted where RFC 5322 §4.4 allows them; `rfc2822()` no longer drops the quotes of `"".""@c.com`.
- `[IPv6:IPv6:…]` is rejected and `[ipv6:…]` accepted (RFC 5321 §4.1.3, RFC 5234 §2.3).
- `rfc6531()` accepts combining marks, emoji and punctuation in unquoted local parts (RFC 6531 §3.3) and applies NFC to quoted ones. Spaces, controls and invisible format characters stay rejected.
- `parseMultiple()` reports `,` as a failure, gives an entry for `@b.com` and `John `, and uses the singular reason for one invalid address.
- `toJson()` substitutes bytes that are not UTF-8 instead of returning `{}`.

- **A comment inside a domain label was removed and the halves joined.** `user@goo(x)gle.com` was accepted as `user@google.com`, a different domain, on every preset. RFC 5322 §3.2.3 CFWS surrounds an atom and never splits it; now `AtextAfterComment`. A comment next to a dot (`a@b(c).co`) is still accepted.
- **Text leaked between the display name and the local part.** `."q"<"q"@x>` gave local part `".q"` and `<"" a@x>` gave `"a"`. Now `UnquotedPeriodInDisplayName` and `WhitespaceInAddress`. Found by the Z3 model.
- **Whitespace followed by a comment was rejected where RFC 5322 allows it**: `a@ (c)b.co`, `<a (c)@b.co>` and `< (c)a@b.co>` now parse.
- **A backslash let a control character into a comment.** `rejectC0Controls` and `rejectC1Controls` refuse controls in comments, but not after `\`, so a line break could reach `ParsedEmailAddress::$comments`. Now `ControlCharInComment`, as in quoted strings. Found by KLEE.
- **A source route was accepted without being checked.** With `allowObsRoute` on, anything between `<@` and `:` was taken, so `<@:a@b.co>` and `<@"junk (:a@b.co>` parsed. The route must now be an RFC 5322 §4.4 obs-domain-list, of atext, literals (IPv6 included) and comments; otherwise `DomainInvalid`.
- **Dot rules did not look past CFWS next to a quoted word.** `"a". @b`, `"a".(c)@b` and `a.(c)."b"@c` were accepted with a trailing or doubled dot in the local part; `rfc5322()` rejects them now.
- **Whitespace between a quoted local part and `@` turned the local part into a display name.** `"x" @example.com` parsed as name `x` and address `""@example.com`; RFC 5322 §3.2.4 allows CFWS after a quoted-string, so it is now `"x"@example.com`, as `x @example.com` already was.
- **A `>` with no `<` was accepted.** `a@example.com>` and `a@[1.2.3.4]>` parsed as valid on every preset; `>` only closes an angle-addr (RFC 5322 §3.4). Now `UnmatchedClosingAngle`. Found by the Lean model of the parser.
- **`rfc5321()` and `rfc6531()` accepted a quoted word mixed with other words.** `"a".b@x`, `a."b"@x` and `"a"."b"@x` were accepted and rewritten as `"a.b"@x`, but RFC 5321 §4.1.2 Local-part is Dot-string / Quoted-string, so a Quoted-string is the whole local part. They are now `ObsLocalPartNotAllowed` when `validateQuotedContent` is on and `allowObsLocalPart` is off. `rfc5322()`, `rfc2822()` and `new ParseOptions()` still accept them as RFC 5322 §3.4.1 obs-local-part. Found by the Lean model of the parser.
- **`allowQuotedString`, `allowDomainLiteral` and `allowUtf8Domain` had no effect.** The rules were documented, set by every preset and settable with `withX()`, but the parser never read them. They are now enforced. `allowQuotedString` and `allowDomainLiteral` are on in every preset, so presets are unaffected. `allowUtf8Domain` is off in `rfc5321()`, `rfc5322()` and `rfc2822()`, which now reject `user@münchen.de` (`Utf8NotAllowedInDomain`): RFC 5321 §4.1.2 `Domain` is ASCII. Use `rfc6531()`, the A-label form (`xn--mnchen-3ya.de`), or `->withAllowUtf8Domain(true)`. With `allowDomainLiteral` off, a bare dotted quad (`user@192.0.2.1`), which the parser stores as a literal, is rejected too.
- **A `"0"` component was treated as absent.** String accumulators were tested for truthiness, and PHP treats `"0"` as false: `0@example.com` was rejected, `"0"@example.com` became `""@example.com`, `a@b.com, 0` reported success with the `0` dropped, and a domain of `0` skipped the FQDN check.
- **`ParsedEmailAddress::canonical()` named a different mailbox for quoted-pairs.** It re-quoted `localPartParsed` / `nameParsed`, which keep quoted-pairs escaped, so `"a\"b"@x` rendered as `"a\\\"b"@x` and grew on each pass. It now decodes the value first: the output parses back to the same local part and display name, and is idempotent. `"a\bc"@x` now canonicalizes to `abc@x`.
- **`canonical()` quoted UTF-8 local parts.** RFC 6532 §3.2 makes UTF-8 atext, so `é@x` is a dot-atom, but `canonical()` rendered `"é"@x`. The two added octets could push a 64-octet local part past the RFC 5321 limit, so the canonical form no longer parsed. It now leaves such local parts unquoted (found by the new fuzzing seeds).
- **An atom directly before a quoted word was merged into another mailbox.** `a""@x` parsed as `a@x` and `a"b"@x` as `ab@x`. In a local part, words join only with `.` (RFC 5322 §3.4.1), so these are now rejected (`MisplacedQuote`), mirroring `AtextAfterQuotedString` for the opposite order. In a display name the two words form a valid phrase (§3.2.5) and are kept in order: `J"oe" <a@b.com>` yields `Joe` (was `oe J`).
- **Words before a quoted word inside an angle-addr were dropped.** `Name <a."b c"@example.com>` parsed as `"b c"@example.com`; it is now `"a.b c"@example.com`. A quoted word followed by a dot inside `<…>` (`<"x".y@…>`) is no longer misreported as a leading dot.
- **Dot placement around quoted words.** A leading dot (`."x"@…`) is rejected unless `allowObsLocalPart` is on, and a trailing dot (`"x".@…`) is rejected in the dot-atom presets, matching the rules already applied to unquoted local parts.
- **Unterminated angle-addr was accepted.** `<a@example.com` with no `>` is now `IncompleteAddress`. Whitespace before the closing `>` is CFWS and no longer ends the address early.
- **An angle-addr reopening after the domain reported an internal error.** `a@[1.2.3.4]<b@x>` returned `ParserConfusion`; it is now `MultipleOpeningAngle`.

## [3.9.0]

Internal refactor of the `parse()` state machine into per-state handler methods backed by a new `ParseContext` object. Behavior-preserving and fully backward compatible — no public or protected signature changed and output is byte-identical. Adds the `ParseContext` type and deprecates `Parse::validateLocalPart()` (removed in 4.0). See [ARCHITECTURE.md](ARCHITECTURE.md).

### Changed
- **Internal: `Parse::parse()` decomposed** into a per-state handler dispatch loop backed by a new `ParseContext` accumulator object. Pure structural refactor — no change to parsing logic, conditions, ordering, error codes, or output shape; the address arrays and `ParsedEmailAddress` objects are byte-identical, and **no public or protected method signature changed** (fully backward compatible). A fresh `ParseContext` is created per call and never stored on the parser, so `parse()` is reentrant across a `localPartNormalizer` callback. See [ARCHITECTURE.md](ARCHITECTURE.md).

### Deprecated
- **`protected Parse::validateLocalPart(array $emailAddress)`** — deprecated, removed in 4.0. It keeps its original `array` signature and remains a live extension point (a subclass override is still invoked), so existing subclasses keep working; going forward, customize validation through `ParseOptions` instead. The new `ParseContext` accumulator is `@internal` — its field shape is not a stable API.

## [3.8.0]

Adds opt-in homoglyph / confusable-domain detection. Additive and off by default — no behavior change unless you enable it.

### Added
- **Optional homoglyph / confusable-domain detection.** `ParseOptions::withDetectConfusableDomain(true)` flags mixed-script "look-alike" domains (e.g. `аpple.com` with a Cyrillic `а`) via the intl `Spoofchecker`. This is a **security-policy signal, not RFC validity**: the address stays valid, and the result carries a new `ParsedEmailAddress::$domainIsSuspicious` field (also `domain_is_suspicious` in the array API). Off by default. Legitimate single-script international domains (e.g. `почта.рф`, `münchen.de`) are **not** flagged. Full confusable-against-a-target-list matching ("looks like `paypal.com`") remains out of scope — it needs a caller-supplied brand set.

## [3.7.0]

RFC-conformance and robustness release, driven by differential testing against the `dominicsayers/isemail` corpus and by adversarial/metamorphic fuzzing (strict-preset corpus false-accepts 14 → 1, the last being the intentional, now-toggleable trailing root dot). **Heads-up:** several previously-accepted malformed forms are now rejected (see Fixed) — a behavior change for callers that relied on the old leniency. Also fixes an O(n²) denial-of-service on malformed input.

### Added
- **`ParseOptions::$rejectTrailingDot`** (`withRejectTrailingDot()`) — reject the RFC 5321 §2.3.5 trailing root-label dot (`test@iana.org.`) instead of accepting/stripping it. Default `false` (unchanged behavior).
- **`ParseOptions::$strictMultiWhitespace`** (`withStrictMultiWhitespace()`) — in multi-address mode, reject obsolete internal folding whitespace per-address (e.g. `local @domain`) while whitespace still separates addresses. Default `false` (multi stays loose, as before).

### Fixed
Conformance (over-acceptance now correctly rejected under the strict presets):
- **Comment quoted-pairs** — a backslash inside a comment starts a quoted-pair (RFC 5322 §3.2.1), so `(comment\)test@…` no longer treats `\)` as the closing paren (correctly reported unterminated).
- **Control characters in comments and quoted strings** — a bare CR/LF or other C0 control in comment content (`ControlCharInComment`) or a quoted string (`InvalidCharInQuotedString`) is rejected when `rejectC0Controls` is set; **DEL (0x7f)** is excluded alongside them; **C1 controls** (U+0080–U+009F) in comments are rejected when `rejectC1Controls` is set (rfc6531).
- **atext after a comment** — a comment may not split one unquoted local-part atom (RFC 5322 §3.2.3); `test(comment)test@…` is rejected (`AtextAfterComment`). The verdict is deferred to `@` vs `<`, so a comment between words of a **display-name phrase** (`John(comment)Doe <a@b.com>`, legal per §3.2.5) stays valid.
- **Quoted-string boundaries** — a token abutting a quoted-string with no separating dot (`"x"y@`, `"x"(c)y@`, `"x"(c)"y"@`) is rejected (`AtextAfterQuotedString`).
- **Unclosed domain literal** — `test@[1.2.3.4` (no `]`) is rejected.
- **Dangling trailing fold** — in single-address mode, trailing whitespace containing a character excluded from the effective set (e.g. a CR/LF after a space) is rejected instead of silently truncating.

Correctness (previously-rejected valid input now accepted, or wrong error corrected):
- **Quoted-string as a non-first local-part word** — `"x"."y"@`, `x."y"@`, `"a b"."c"@` are accepted (valid `obs-local-part`); they used to surface the internal `ParserConfusion` code.
- **`ParserConfusion` no longer reaches callers** — the remaining path (a domain literal after domain characters, `user@a[1.2.3.4]`) is rejected up front as `InvalidOpeningBracket`. A 500k-input fuzz confirms the code is unreachable.
- **Angle-addr with a domain-literal** — `<user@[1.2.3.4]>` / `Name <user@[1.2.3.4]>` are accepted (`<user@ >` / `<user@[]>` still fail).
- **Empty quoted local part round-trip** — `canonical()` renders an empty local part as `""` (it dropped it), and `<""@host>` is no longer mistaken for the "no local part" that begins an obs-route.
- **Whitespace flanking a separator** — `a@b.com , c@d.com` no longer fails the following address with a spurious "misplaced separator".

Robustness:
- **O(n²) on malformed input** — a long run of structural-error characters (`@@@@…`, `....`, quotes) was quadratic because the invalid → skip-ahead path re-interpolated the full input into a log string every character (built even under a `NullLogger`). Now fires once on the transition to invalid; linear (~50× faster on pathological input).

### Testing
- Adversarial property tests (`tests/PropertyTest.php`): a structural-token generator that exercises the error/edge paths, plus metamorphic invariants (single/multi consistency, `canonical()` round-trip, angle-wrap preserves validity) and a linear-time guard for malformed input. Deterministic via `SEED`.

## [3.6.0]

RFC conformance and whitespace configurability. **Two behavior changes** for strict-mode callers: `parseSingle`/single-address parsing now rejects surrounding CR/LF by default (see Added → single-address whitespace strictness), and several previously-accepted malformed forms are now rejected (see Fixed). This release also **re-ships the v3.4.0 main-loop performance work** that was accidentally missing from 3.4.0 and 3.5.0.

### Fixed
Structural over-acceptance bugs surfaced by gold-standard differential testing (dominicsayers/isemail corpus):
- **Unclosed domain literal** — `test@[1.2.3.4` (no closing `]`) is now rejected (`UnterminatedSquareBracket`). The end-of-input unterminated-delimiter check is now keyed on the parser state rather than on `quote_temp`, so unclosed brackets, comments, and obs-routes are all caught.
- **Unbalanced nested comment** — a leading comment now opens at nest level 1 (matching the in-address entry), so `((comment)test@…` is no longer treated as closed after a single `)`.
- **atext/quote abutting a quoted-string** — `"test"test@…` and `"test""test"@…` are now rejected (`AtextAfterQuotedString`, a new `ParseErrorCode`); a quoted-string is a whole word (RFC 5322 §3.2.4). `"word".atom` (obs `word "." word`) stays valid.
- **Restored the v3.4.0 main-loop optimizations** — `mb_str_split()` single-pass tokenization and loop-invariant getter hoisting were accidentally reverted in the v3.4.0 release commit and shipped missing in 3.4.0/3.5.0. Reinstated.

### Added
- **Configurable whitespace policy.** `ParseOptions::$allowedWhitespace` (default `[' ', "\t", "\r", "\n"]`) defines which whitespace characters are treated as insignificant (folding/separators; trimmable); restrict it to enforce strictness (e.g. `[' ', "\t", "\n"]` to reject a lone CR). Builder: `withAllowedWhitespace()`.
- **Single-address whitespace strictness.** In single-address parsing (`parseSingle` / `parse(..., multiple: false)`), CR and LF surrounding the address are now rejected by default — a lone addr-spec has no line endings; spaces/tabs still trim. `ParseOptions::$trimSingleAddressWhitespace` (`withTrimSingleAddressWhitespace(true)`) opts back into liberal trimming. Multi-address parsing is unchanged: CR/LF act as separators per the policy.

## [3.5.0]

Local-part correctness and configurability. **Heads-up:** `rfc5322()` is now stricter about dot placement (see Changed) — a behavior change for callers relying on the previous permissive dot handling; the old behavior is one builder call away.

### Fixed
- **Empty quoted local-part** (`""@domain`): the `rejectEmptyQuotedLocalPart` option (default `false`) now actually takes effect. Previously an empty quoted local-part was rejected as `incomplete_address` by the state machine before the option was consulted, because an empty quote leaves `quote_temp` empty and the `@` handler used content-emptiness as the "was quoted" signal. The closing-quote handler now records the quote explicitly (and a display-name quote resets it so the real local-part stays unquoted).

### Changed
- **`rfc5322()` dot-atom enforcement** (behavior change): the `rfc5322()` preset now rejects a leading, trailing, or consecutive dot in the local part (`.a@`, `a.@`, `a..b@`), enforcing dot-atom per §3.2.3. This matches the actual obs-local-part ABNF (§4.4: `word *("." word)`, words non-empty). The previous permissive behavior remains available via `rfc2822()` or `ParseOptions::rfc5322()->withAllowObsLocalPart(true)`.

### Notes
- The RFC 5321 §4.5.3.1 length limits (64-octet local part, etc.) can be disabled wholesale with `->withEnforceLengthLimits(false)`, or customized via `->withLengthLimits(new LengthLimits(...))`. Now covered by tests.

## [3.4.0]

Performance release. The two main-loop optimizations below compound to roughly **25–30% faster parsing on typical mixed inputs**, and more on longer and batch inputs where the O(n²)→O(n) change dominates. No API or behavior changes — all existing callers are unaffected.

### Changed
- **Performance**: the main parse loop splits the input once via `mb_str_split()` instead of calling `mb_substr($emails, $i, 1, $encoding)` on every character (and every look-ahead). For multi-byte encodings each `mb_substr` rescanned from the start of the string — O(n) per call, O(n²) over the loop; the single split is O(n). ~10–27% faster across the benchmark suite, with the largest gains on longer inputs (batch parsing, obs-route, comment extraction).
- **Performance**: hoisted the immutable separator, banned-character, and whitespace-separator config out of the per-character loop. These getters returned the same value on every character; fetching them once before the loop removes a method call (and its surrounding opcodes) per character — a further ~19% on a mixed-input micro-benchmark.

### Added
- Benchmark baseline tooling: `composer bench:baseline` records a tagged PhpBench reference and `composer bench:compare` diffs a run against it, plus a non-blocking CI job that compares each PR against its base commit on the same runner. Reference figures and workflow in `benchmarks/BASELINE.md`.

## [3.3.2]

### Fixed
- **PHP 8.6 deprecation** ([#57](https://github.com/mmucklo/email-parse/issues/57)): `validateDomainName()` no longer calls `mb_regex_encoding()`/`mb_split()`, both of which emit `E_DEPRECATED` under PHP 8.6 (the underlying oniguruma library is unmaintained). The domain is already ASCII at that point (post-punycode, via `normalizeDomainAscii()`), so label splitting now uses a plain `explode('.', …)` and the hyphen-boundary checks use `substr()` instead of `mb_substr()`. The unused `$encoding` parameter was dropped — the sole caller never passed it. Behavior is unchanged.

### Added
- **CI matrix** extended to PHP 8.5 (required) and PHP 8.6 (experimental, `continue-on-error` against nightly with `--ignore-platform-req=php+`), so removed/deprecated functions surface early without nightly breakage blocking PRs.
- **Regression tests** around the domain validator and the MB/encoding paths it sits in: trailing-hyphen and invalid-character domain labels, over-255-octet domains, non-UTF-8 (ISO-8859-1) and variable-width (Shift-JIS) tokenization, RFC 5321 §4.5.3.1 length boundaries (accept-at-max / reject-one-over), `PunycodeConversionFailed` and `LocalPartCannotBeNormalized` (neither previously triggered by a functional test), and graceful handling of a mismatched caller encoding. Malformed-UTF-8 assertions are gated on a runtime mbstring probe: PHP 8.1/8.2 preserve invalid bytes (rejected at the guard), 8.3+ substitute them during tokenization.

## [3.3.1]

### Fixed
- **Quoted-pair validation bug**: `validateQuotedContent` (enabled by default in `rfc5321()` and `rfc6531()` presets) incorrectly rejected valid backslash-escape sequences like `"a\ b"@example.com` with "Invalid character in quoted string: byte 92". A `continue` statement was mistakenly removed during a Scrutinizer cleanup in v3.0; the qtextSMTP byte check then ran against the backslash itself instead of skipping the already-validated quoted-pair. Restored the `continue` with a comment explaining why it is not redundant.

### Added
- Property-based tests (`tests/PropertyTest.php`): 10 randomized invariants (200 iterations each) verifying no-crash on arbitrary bytes, determinism, reason+code consistency, severity classification, Stringable contract, toArray round-trip, valid-address round-trip, and all-presets-never-crash. Deterministic via `SEED` envvar.
- `CONTRIBUTING.md`: developer setup guide covering all `composer` scripts, test-case guidance, code-style rules, PHPStan level 8 expectations, and RFC citation conventions.
- Infection mutation testing thresholds raised from 74%/79% to 80%/85% MSI after targeted test-strengthening (+100 assertions, −60 surviving mutants).
- PHPBench performance baseline (`benchmarks/ParseBench.php`): 10 subjects covering ASCII, UTF-8, IDN, obs-route, batch, and streaming throughput.
- PHPStan level bumped from 6 to 8; four nullable-return guards added to satisfy stricter inference.

## [3.3.0]

Serialization and ergonomic polish for the typed value objects, a canonical display-form method, and an opt-in local-part normalizer callback. All additions are non-breaking for v3.2 callers.

### Added
- `ParsedEmailAddress::toArray(): array` — round-trips to the legacy array shape produced by `Parse::parse()`. Useful when mixing typed and array-based code.
- `ParsedEmailAddress::toJson(int $flags = 0): string` — convenience wrapper over `json_encode` with `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`. `ParseErrorCode` serializes to its backing string value.
- `ParseResult::toArray()` and `ParseResult::toJson()` — same for the multi-address container; each entry is serialized via `ParsedEmailAddress::toArray()`.
- `ParsedEmailAddress implements \Stringable` — `(string) $parsed` returns the `simpleAddress` for valid addresses, empty string otherwise. Lets a parsed address drop directly into string contexts (logging, templates, etc.).
- `ParsedEmailAddress::canonical(): string` — canonical RFC 5322 display form with minimal quoting per §3.2.4 (local-part) and §3.2.5 (phrase). Drops unnecessary quotes that `$address` may preserve from the input, and adds quotes only where required. Returns empty string for invalid addresses.
- `ParseOptions::$localPartNormalizer` (readonly `?\Closure`) + `withLocalPartNormalizer(?callable)` fluent builder. The callback `fn(string $localPart, string $domain): string` is invoked after local-part validation succeeds; the returned string replaces `local_part_parsed` in the output. Typical uses: Gmail dot-insensitivity, `+tag` plus-addressing, or any domain-specific canonicalization. `originalAddress` still preserves the verbatim input.

### Changed
- None — all additions; no behavior changes for existing callers.

## [3.2.0]

Streaming batch parsing, severity classification for validation errors, RFC 5322 §4.4 obs-route support, and broader CFWS tolerance around addr-spec boundaries. All additions are non-breaking for v3.1 callers.

### Added
- `Parse::parseStream(iterable, string): Generator<ParsedEmailAddress>` — lazy batch parsing that yields one typed address at a time, reducing memory footprint for large inputs (CSV rows, pipelines, etc.). Each input item may itself contain multiple separator-delimited addresses.
- `ValidationSeverity` backed enum with `Critical`, `Warning`, `Info` cases. Callers can distinguish structural parse failures (Critical) from policy violations where the address is syntactically well-formed (Warning) to accept soft failures in non-SMTP contexts.
- `ParseErrorCode::severity(): ValidationSeverity` — every error code is now classified. 13 codes are Warning (UTF-8 rejection, C0/C1 controls, empty-quoted, FQDN requirement, IP global-range, length limits, punycode conversion); all others are Critical.
- `ParsedEmailAddress::invalidSeverity(): ?ValidationSeverity` — derived from `invalidReasonCode`; returns `null` when the address is valid.
- RFC 5322 §4.4 obs-route support: `<@host1,@host2:user@host3>` source-route prefixes are recognized and stripped; the real addr-spec becomes the parsed address. The route string is captured on `ParsedEmailAddress::$obsRoute`. Gated by `ParseOptions::$allowObsRoute` (default `false`; enabled in `rfc5322()` and `rfc2822()`).
- `ParseOptions::$allowObsRoute` property and `withAllowObsRoute()` fluent builder.
- `obs_route` field on the array output of `Parse::parse()` (populated when an obs-route is consumed; `null` otherwise).

### Changed
- RFC 5322 §3.2.2 CFWS: folding whitespace is now absorbed at dot-atom boundaries and around angle-addr delimiters via look-ahead in the whitespace handler. Previously-rejected inputs like `local @domain.com`, `local@ domain.com`, `<  local@domain.com  >`, `<local @ domain.com>`, and multi-line folded whitespace now parse successfully.
- Parser internal: added `STATE_OBS_ROUTE` state for absorbing obs-route prefixes; added `in_angle_addr` and `obs_route` tracking fields to the internal email-address accumulator.
- `composer stan` now runs with `--memory-limit=512M` to accommodate the larger codebase.

### Fixed
- None — no behavior regressions; only additions and tolerance expansions.

## [3.1.0]

Immutable `ParseOptions`, typed value-object output, structured error codes, and two new validation rules. All additions are non-breaking for v3.0 callers; readonly rule properties are a hard cutover for code that was mutating them directly (the factory methods and deprecated setters continue to work).

### Added
- `ParseErrorCode` backed enum exposing 46 distinct failure codes grouped by category (structural, character-class, dot placement, local-part content, quoted-string, domain, IP literal, length, display-name). Stable string backing values.
- `invalid_reason_code: ?ParseErrorCode` field on every parsed-address entry, populated at every `invalid_reason` emission site alongside the existing string.
- `ParsedEmailAddress` value object — immutable, readonly properties for all per-address fields (`address`, `originalAddress`, `simpleAddress`, `name`, `nameParsed`, `localPart`, `localPartParsed`, `domain`, `domainAscii`, `ip`, `domainPart`, `invalid`, `invalidReason`, `invalidReasonCode`, `comments`). `fromArray()` factory for conversion from the legacy array shape.
- `ParseResult` value object — immutable container for multi-address results (`success`, `reason`, `emailAddresses: list<ParsedEmailAddress>`).
- `Parse::parseSingle(string, string): ParsedEmailAddress` — typed single-address entry point.
- `Parse::parseMultiple(string, string): ParseResult` — typed multi-address entry point.
- `ParseOptions::withX()` fluent builders returning new instances: `withBannedChars`, `withSeparators`, `withUseWhitespaceAsSeparator`, `withLengthLimits`, plus one per rule property (19 builders in total).
- `validateDisplayNamePhrase: bool` rule — enforce RFC 5322 §3.2.5 phrase syntax (atext + WSP only) for unquoted display names. Adds `ParseErrorCode::InvalidDisplayNamePhrase`.
- `strictIdna: bool` rule — apply full IDNA2008 conformance on U-label domains (`IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ | IDNA_NONTRANSITIONAL_TO_ASCII`) per RFC 5891/5892/5893. Enabled by default in `rfc6531()`.

### Changed
- `ParseOptions`: the 15 boolean rule properties are now `readonly` and set via constructor named arguments or the factory presets. Direct assignment such as `$options->requireFqdn = false` now throws `Error` (use `withRequireFqdn(false)` instead).
- `ParseOptions::rfc6531()` preset now includes `strictIdna: true`.
- Existing `parse()` method unchanged — returns the same array shape plus the new `invalid_reason_code` key.

### Fixed
- None — no behavior regressions; only additions.

## [3.0.0]

Configurable RFC compliance presets, immutable length limits, stricter validation, and substantial documentation. See [UPGRADE.md](UPGRADE.md) for migration steps.

### Added
- `ParseOptions::rfc5321()` — RFC 5321 Mailbox preset (strict ASCII SMTP).
- `ParseOptions::rfc6531()` — RFC 6531/6532 preset (full UTF-8 + NFC normalization).
- `ParseOptions::rfc5322()` — RFC 5322 addr-spec preset with `obs-local-part` (recommended default).
- `ParseOptions::rfc2822()` — RFC 2822 maximum-compatibility preset.
- 15 public boolean rule properties on `ParseOptions` exposing previously hard-coded behavior: `allowUtf8LocalPart`, `allowObsLocalPart`, `allowQuotedString`, `validateQuotedContent`, `rejectEmptyQuotedLocalPart`, `allowUtf8Domain`, `allowDomainLiteral`, `requireFqdn`, `validateIpGlobalRange`, `rejectC0Controls`, `rejectC1Controls`, `applyNfcNormalization`, `enforceLengthLimits`, `includeDomainAscii`.
- `domain_ascii` field in parsed-address output (populated when `includeDomainAscii = true`, default in `rfc6531()`).
- NFC Unicode normalization for local-part and domain (RFC 6532 §3.1) when `applyNfcNormalization = true`.
- IDNA UTS#46 punycode (A-label) conversion via `idn_to_ascii()` (RFC 5891/5892).
- C0 control character rejection (RFC 5321 §4.1.2) when `rejectC0Controls = true`.
- C1 control character rejection (RFC 6530 §10.1, RFC 6532 §3.2) when `rejectC1Controls = true`.
- Quoted-string content validation against `qtextSMTP` / `quoted-pairSMTP` (RFC 5321 §4.1.2) when `validateQuotedContent = true`.
- Empty-quoted-local-part rejection (RFC 5321 EID 5414) when `rejectEmptyQuotedLocalPart = true`.
- FQDN requirement (RFC 5321 §2.3.5) when `requireFqdn = true`.
- IP global-range validation for domain-literal addresses (rejects loopback, private, RFC 5736/5737 ranges).
- Trailing root-label dot stripping (RFC 5321 §2.3.5: `example.com.` accepted).
- Documentation: [DESIGN.md](DESIGN.md) (RFC reference), [ROADMAP.md](ROADMAP.md), [UPGRADE.md](UPGRADE.md).

### Changed
- `LengthLimits` is now an immutable value object using PHP 8.1 readonly constructor promotion.
- Default behavior of `new ParseOptions()` preserved — existing v2.x callers do not need to change anything.

### Fixed
- Backslash-escaped quotes (`"a\"b"@x.com`) — pre-existing bug where the backslash-count loop started at the wrong index and never recognized escaped quotes.
- First invalid character in `STATE_START` now reported (was overwritten on each subsequent invalid char).
- `normalizeDomainAscii()` no longer crashes on empty domain (`max(array_keys(count_chars('', 1)))` raised `ValueError`).
- `domain` field is now `''` (not `null`) when an IP literal is detected, matching the initialised type.
- NFC normalization result was previously discarded; `applyNfcNormalization = true` now has effect.
- `validateIpGlobalRange = true` in `rfc5321()` and `rfc6531()` (was inverted; strict presets allowed loopback/private IPs).
- Internationalized domains are NFC-normalized before punycode conversion (RFC 5891 §5.2).
- C1 regex uses Unicode notation `'/[\x{0080}-\x{009F}]/u'` (was raw bytes in `/u` mode, didn't match).
- Quoted-string content is now validated per `qtextSMTP` (was accepted unconditionally in all modes).
- Length check uses unquoted local-part length plus 2 for wire form (was counting enclosing DQUOTEs against the 64-octet limit).
- Error message wording: `per RFC erratum 1690` → `per RFC 3696 EID 1690`; `Email Address contains whitespace` → `Email address contains whitespace`; `in the beginning of an email addresses` → `at the beginning of an email address`.

### Deprecated
The following `ParseOptions` methods are scheduled for removal in v4.0:
- `setBannedChars()`, `setSeparators()`, `setUseWhitespaceAsSeparator()` — pass to constructor instead.
- `setLengthLimits()` — pass to constructor instead.
- `setMaxLocalPartLength()`, `setMaxTotalLength()`, `setMaxDomainLabelLength()` — construct a new `LengthLimits` instance.

### Removed
- `LengthLimits::getMaxLocalPartLength()` / `setMaxLocalPartLength()` — use the readonly `$maxLocalPartLength` property.
- `LengthLimits::getMaxTotalLength()` / `setMaxTotalLength()` — use the readonly `$maxTotalLength` property.
- `LengthLimits::getMaxDomainLabelLength()` / `setMaxDomainLabelLength()` — use the readonly `$maxDomainLabelLength` property.

## [2.8.0] - 2026-02-07
### Added
- RFC 5322 comment extraction: parentheses-delimited comments are captured into a new `comments` array on each parsed address ([#47](https://github.com/mmucklo/email-parse/pull/47)).
- Nested comments are supported and concatenated into a single string.
- README: complete documentation rewrite covering separators, length limits, and IDN ([#48](https://github.com/mmucklo/email-parse/pull/48)).

## [2.7.1] - 2026-02-07
### Changed
- Length-limit error messages now include RFC references and the active limit value, replacing hard-coded numbers ([#46](https://github.com/mmucklo/email-parse/pull/46)).

## [2.7.0] - 2026-02-07
### Added
- `LengthLimits` value object configuring the three RFC 5321 length limits: 64-octet local-part, 254-octet total, 63-octet domain label ([#45](https://github.com/mmucklo/email-parse/pull/45)).
- `LengthLimits::createDefault()` and `LengthLimits::createRelaxed()` (128/512/128) factory methods.
- `ParseOptions::setLengthLimits()` / `getLengthLimits()` plus per-limit convenience accessors.

### Changed
- Length checks switched from `mb_strlen()` (character count) to `strlen()` (octet count) per RFC 5321.
- Error messages reflect the configured limit instead of hard-coded `63` / `254` characters.

## [2.6.1] - 2026-02-07
### Changed
- Separator handling enhancements ([#44](https://github.com/mmucklo/email-parse/pull/44)).

## [2.6.0] - 2026-02-04
### Added
- Configurable separators via `ParseOptions` — supports comma, semicolon, and other custom delimiters; whitespace remains a default separator unless explicitly disabled ([#41](https://github.com/mmucklo/email-parse/pull/41)).

## [2.5.0] - 2026-02-01
### Added
- PHP 8.1 support.
- GitHub Actions CI workflow.
- `php-cs-fixer` integration.

### Fixed
- Edge cases in parser tests; removed redundant tests, added new edge-case tests ([#30](https://github.com/mmucklo/email-parse/pull/30), [#39](https://github.com/mmucklo/email-parse/pull/39)).

### Changed
- Updated Scrutinizer configuration.

## [2.4.1] - 2026-01-26
### Fixed
- `|` and `/` characters now handled correctly in email addresses ([#37](https://github.com/mmucklo/email-parse/pull/37)).

## [2.4.0] - 2026-01-25
### Added
- IPv6 domain-literal support: parses `user@[IPv6:::1]` and validates the address with `FILTER_VALIDATE_IP | FILTER_FLAG_IPV6` and global-range checks.
- Additional test cases for IPv6 addresses ([#36](https://github.com/mmucklo/email-parse/pull/36)).

### Removed
- Dependency on `laminas-validator`; validation logic moved into `Parse` ([#36](https://github.com/mmucklo/email-parse/pull/36)).

## [2.3.0] - 2025-11-07
### Added
- PHP 8 support.
- Type declarations across the public API ([#34](https://github.com/mmucklo/email-parse/pull/34)).

### Changed
- Bumped `psr/http-message` to support 2.x ([#34](https://github.com/mmucklo/email-parse/pull/34)).
- Resolved deprecation notices.

## [2.2.1] - 2023-01-03
### Removed
- Remaining punycode references after migration to Symfony polyfill ([#31](https://github.com/mmucklo/email-parse/pull/31)).

## [2.2.0] - 2023-01-03
### Added
- `ParseOptions` class for configuring parser behavior, originally to support overriding banned characters ([#22](https://github.com/mmucklo/email-parse/issues/22), [#23](https://github.com/mmucklo/email-parse/pull/23)).

### Changed
- Punycode handling replaced by `symfony/polyfill-intl-idn` ([#28](https://github.com/mmucklo/email-parse/pull/28)).
- Code style cleanup ([#29](https://github.com/mmucklo/email-parse/pull/29)).

### Fixed
- String interpolation issue ([#25](https://github.com/mmucklo/email-parse/pull/25)).

## [2.1.0] - 2021-09-16
### Added
- Internationalization support: accepts accented characters in display names without escaping ([#16](https://github.com/mmucklo/email-parse/issues/16)).
- New tests for issues [#10](https://github.com/mmucklo/email-parse/issues/10) (underscore in local-part) and [#12](https://github.com/mmucklo/email-parse/issues/12).
- `Parse::setOptions()` to swap parser options post-construction.

### Changed
- Migrated `zend-validator` → `laminas-validator` ([#21](https://github.com/mmucklo/email-parse/pull/21)).
- Bumped minimum PHP requirement to 7.1.

### Removed
- `laminas-validator` dependency for the IP path ([#20](https://github.com/mmucklo/email-parse/issues/20)).

## [2.0.0] - 2017-04-14
### Changed
- Dropped support for end-of-life PHP versions; targets PHP 7.1+.
- PSR-2 code-style cleanup, internal refactoring (`DRY` improvements).
- Added `composer.lock` and code-coverage tooling.
- Enabled Scrutinizer CI.

## [1.0.0] - 2015-09-15
First stable release. Includes the `0.4.x` PSR-4 autoloading and Travis CI fixes.

## [0.4.3] - 2015-09-15
### Changed
- Travis CI: switched to container-based builds.

## [0.4.2] - 2015-09-15
### Fixed
- Test namespace.
- PSR-4 autoloading configuration.

## [0.4.1] - 2015-09-15
### Fixed
- `composer.json` metadata.

## [0.4.0] - 2015-09-15
### Changed
- PSR-4 autoloading.
- Refactoring preparation.

## [0.3.2] - 2015-07-07
### Removed
- Old references in code and docs.

## [0.3.1] - 2015-07-07
### Changed
- Updated `composer.json` and README.

## [0.3.0] - 2015-07-07
### Added
- YAML-driven test fixtures (`tests/testspec.yml`) for easier maintenance.
- PSR-3 logger integration via `psr/log ~1.0`.

### Changed
- PHP CS cleanup.

## [0.2.0] - 2015-07-07
Initial public release on Packagist. Provides batch parsing of one or more comma-/whitespace-separated email addresses with display name, local-part, domain, and IP literal extraction.
