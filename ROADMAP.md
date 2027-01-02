# Roadmap

Plans, not promises. [CHANGELOG.md](CHANGELOG.md) lists what was released.

## Deprecations

- **v3.0 → removed v4.0:** the `ParseOptions` mutating setters (`setBannedChars`, `setSeparators`, `setUseWhitespaceAsSeparator`, `setLengthLimits`, `setMaxLocalPartLength`, `setMaxTotalLength`, `setMaxDomainLabelLength`) were deprecated in v3.0 and are removed in v4.0. The state fields are `public readonly`; configure via the constructor or `withX()` builders.
- **v3.0:** `LengthLimits` moved to readonly constructor promotion (getters/setters removed — see [UPGRADE.md](UPGRADE.md)).
- **v3.9 → removed v4.0:** `protected Parse::validateLocalPart(array $emailAddress)` was deprecated in 3.9 and is removed in 4.0 (now a `private` `ParseContext`-based method). Validation is customized via `ParseOptions`.
- **v3.10:** runtime `E_USER_DEPRECATED` notices (`trigger_deprecation()`) for every deprecation. Newly deprecated: overriding `validateLocalPart()` / `validateDomainName()` / `parse()` (reported once per subclass; both validators are `private` in 4.0, and the typed methods no longer call `parse()`), and `parse()`, `getInstance()`, `setOptions()` (removal targeted for v5.0).
- **v3.10 → rejected v4.0:** an international domain under `rfc5321()`, `rfc5322()` and `rfc2822()`; a trailing dot or a name without angle brackets under `rfc5321()`, `rfc5322()` and `rfc6531()`; `"a".b@example.com` under `rfc5321()` and `rfc6531()`; text after the address in `parseSingle()`. An option accepts each of them: see [UPGRADE.md](UPGRADE.md).
- **v4.0:** `ParseOptions` pass-through getters (`getBannedChars`, `getSeparators`, `getUseWhitespaceAsSeparator`, `getLengthLimits`, `getAllowedWhitespace`) marked `@deprecated` — read the `public readonly` property instead; removal targeted for v5.0. (The `getMax*Length()` helpers stay — they read into `$lengthLimits`.)
- **v4.0:** `Parse::setLogger()` returns `void` via `LoggerAwareInterface`: a breaking change, not a deprecation.

## v4.1: error messages in other languages

An error is a `ParseErrorCode` with parameters, and the text is made from them. That
allows translations, lets a framework use its own translator, and lets a port to
another language share `tests/testspec.yml`. `invalid_reason` stays English by default.

- [ ] `ParsedEmailAddress::$messageParameters` (`array<string, scalar>`): the parameters of the message (`['limit' => 64]`), or `[]`. They are named, not positional, because word order differs between languages.
- [ ] A `MessageProvider` interface that makes the text from the code and the parameters. `EnglishMessageProvider` is the default; another one can be passed to `Parse`.
  ```php
  interface MessageProvider
  {
      /** @param array<string, scalar> $parameters */
      public function message(ParseErrorCode $code, array $parameters = [], ?string $locale = null): string;
  }
  ```
- [ ] `testspec.yml` checks codes and parameters, not the text.

## v4.2: DNS

- [ ] DNS/MX lookup through a `DnsValidator` callback interface. Off by default, because lookups are slow. Adds a parameter to the `Parse` constructor.

## v4.3: groups and look-alike domains

- [ ] Group syntax (RFC 6854, `Name: a@b.com, c@d.com;`, and the empty group `Name:;`). The members are added to `emailAddresses`, each with an optional `->group` name. `ParseResult::groups()` returns the groups, empty ones included, as `ParsedGroup { string $name; ParsedEmailAddress[] $addresses }`. This adds to the output without changing it, so it does not need a major version.
- [ ] Compare a domain with a list of names to protect (`Spoofchecker::areConfusable()`). How the caller passes the list is not designed yet.

## v5.0

- [ ] Remove `Parse::parse()`, `getInstance()` and `setOptions()`.
- [ ] Make the `$options` and `$logger` properties of `Parse` `readonly`, once `setOptions()` is gone.
- [ ] Remove the `ParseOptions` getters that 4.0 deprecates.

## Backlog

No version assigned.

Code:
- [ ] Group the many `ParseOptions` constructor parameters into value objects, such as `LocalPartRules` and `DomainRules`. Breaking, so 5.0 at the earliest.
- [ ] Move validation, IDNA conversion and NFC out of `Parse` into classes of their own.
- [ ] Keep the characters and their count in one place: the parse loop and `ParseContext` both hold them. Measure the speed first.
- [ ] Use less memory for very large inputs, by reading in chunks: the array of characters takes most of it.

Tests:
- [ ] Mutation score of 85% or more (`composer infect`).
- [ ] Line coverage of 95% or more for the whole project.

Integrations and ports:
- [ ] `mmucklo/email-parse-symfony` (`Constraint` and `ConstraintValidator`) and `mmucklo/email-parse-laravel` (validation rule and service provider), in repositories of their own. They wrap the typed API of 4.0 and use the framework's translator as the `MessageProvider`.
- [ ] A PSR-14 `ParsedAddressEvent`, for observability.
- [ ] Ports to other languages, such as JavaScript and Python. `tests/testspec.yml` is the shared test suite, `ARCHITECTURE.md` describes the algorithm, and `ParseErrorCode` identifies the errors.

Documentation:
- [ ] Move the reference tables of the README into `docs/`.
