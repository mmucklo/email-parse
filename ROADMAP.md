# Roadmap

Plans, not promises. [CHANGELOG.md](CHANGELOG.md) lists what was released.

## Deprecations

- **v3.0:** `LengthLimits` moved to readonly constructor promotion (getters/setters removed — see [UPGRADE.md](UPGRADE.md)). The `ParseOptions` setters (`setBannedChars`, `setSeparators`, `setUseWhitespaceAsSeparator`, `setLengthLimits`, `setMaxLocalPartLength`, `setMaxTotalLength`, `setMaxDomainLabelLength`) are marked `@deprecated` and still functional; removal is targeted for v4.0.
- **v3.9:** `protected Parse::validateLocalPart(array $emailAddress)` marked `@deprecated`. Still functional and still a live extension point (subclass overrides are invoked), but customizing validation via `ParseOptions` is the supported path; removal is targeted for v4.0 (see Planned below).
- **v3.10:** runtime `E_USER_DEPRECATED` notices (`trigger_deprecation()`) for every deprecation. Newly deprecated: overriding `validateLocalPart()` / `validateDomainName()` / `parse()` (reported once per subclass; sealed or bypassed in 4.0), `validateDomainName()` itself (private in 4.0), and `parse()`, `getInstance()`, `setOptions()` (removal targeted for v5.0).

## v4.0

- Remove the `ParseOptions` setters, and make every option a `readonly` property.
- `parseSingle()`, `parseMultiple()` and `parseStream()` no longer call `parse()`.
- Make `validateLocalPart()` and `validateDomainName()` private.
- `Parse::setLogger()` returns `void` (`Psr\Log\LoggerAwareInterface`).

## v4.1: error messages in other languages

An error is a `ParseErrorCode` with parameters, and the text is made from them. That
allows translations, lets a framework use its own translator, and lets a port to
another language share `tests/testspec.yml`. `invalid_reason` stays English by default.

- [ ] `ParsedEmailAddress::$messageParameters`: the named parameters of the message (`['limit' => 64]`), or `[]`.
- [ ] A `MessageProvider` interface that makes the text from the code and the parameters, with `EnglishMessageProvider` as the default.
- [ ] `testspec.yml` checks codes and parameters, not the text.

## Later 4.x

- [ ] DNS/MX lookup through a `DnsValidator` callback, off by default.
- [ ] Compare a domain with a list of names to protect (`Spoofchecker::areConfusable()`).
- [ ] Group syntax (RFC 6854, `Name: a@b.com, c@d.com;`): the members are added to `emailAddresses`, and `ParseResult::groups()` returns the groups.

## v5.0

- [ ] Remove `Parse::parse()`, `getInstance()` and `setOptions()`.
- [ ] Remove the `ParseOptions` getters that 4.0 deprecates.

## Ideas

- Group the many `ParseOptions` constructor parameters into value objects. Breaking.
- Move validation and IDNA conversion out of `Parse` into classes of their own.
- Symfony and Laravel packages.
- Use less memory for very large inputs: the array of characters takes most of it.
- Move the reference tables of the README into `docs/`.
- Mutation score of 85% or more (`composer infect`).
