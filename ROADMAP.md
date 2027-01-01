# Roadmap

Plans, not promises. [CHANGELOG.md](CHANGELOG.md) lists what was released.

## Deprecations

- **v3.0:** `LengthLimits` moved to readonly constructor promotion (getters/setters removed — see [UPGRADE.md](UPGRADE.md)). The `ParseOptions` setters (`setBannedChars`, `setSeparators`, `setUseWhitespaceAsSeparator`, `setLengthLimits`, `setMaxLocalPartLength`, `setMaxTotalLength`, `setMaxDomainLabelLength`) are marked `@deprecated` and still functional; removal is targeted for v4.0.
- **v3.9:** `protected Parse::validateLocalPart(array $emailAddress)` marked `@deprecated`. Still functional and still a live extension point (subclass overrides are invoked), but customizing validation via `ParseOptions` is the supported path; removal is targeted for v4.0 (see Planned below).
- **v3.10:** runtime `E_USER_DEPRECATED` notices (`trigger_deprecation()`) for every deprecation. Newly deprecated: overriding `validateLocalPart()` / `validateDomainName()` / `parse()` (reported once per subclass; sealed or bypassed in 4.0), `validateDomainName()` itself (private in 4.0), and `parse()`, `getInstance()`, `setOptions()` (removal targeted for v5.0).
- **v3.10:** accepting an international domain under `rfc5321()`, `rfc5322()` and `rfc2822()`; a trailing dot or a name without angle brackets under `rfc5321()`, `rfc5322()` and `rfc6531()`; `"a".b@example.com` under `rfc5321()` and `rfc6531()`; text after the address in `parseSingle()`. Accepted with a notice, rejected in v4.0. An option decides each: see [UPGRADE.md](UPGRADE.md#addresses-that-40-rejects).

## v4.0

- Reject the addresses that 3.10 accepts with a notice, and remove `ParseOptions::isDeferred()`.
- Remove the `ParseOptions` setters, and make every option a `readonly` property.
- `parseSingle()`, `parseMultiple()` and `parseStream()` no longer call `parse()`.
- Make `validateLocalPart()` and `validateDomainName()` private.
- `Parse::setLogger()` returns `void` (`Psr\Log\LoggerAwareInterface`).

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
