# Roadmap

Plans, not promises. [CHANGELOG.md](CHANGELOG.md) lists what was released.

## Deprecations

- **v3.0 → removed v4.0:** the `ParseOptions` mutating setters (`setBannedChars`, `setSeparators`, `setUseWhitespaceAsSeparator`, `setLengthLimits`, `setMaxLocalPartLength`, `setMaxTotalLength`, `setMaxDomainLabelLength`) were deprecated in v3.0 and are removed in v4.0. The state fields are `public readonly`; configure via the constructor or `withX()` builders.
- **v3.0:** `LengthLimits` moved to readonly constructor promotion (getters/setters removed — see [UPGRADE.md](UPGRADE.md)).
- **v3.9 → removed v4.0:** `protected Parse::validateLocalPart(array $emailAddress)` was deprecated in 3.9 and is removed in 4.0 (now a `private` `ParseContext`-based method). Validation is customized via `ParseOptions`.
- **v3.10:** runtime `E_USER_DEPRECATED` notices (`trigger_deprecation()`) for every deprecation. Newly deprecated: overriding `validateLocalPart()` / `validateDomainName()` / `parse()` (reported once per subclass; both validators are `private` in 4.0, and the typed methods no longer call `parse()`), and `parse()`, `getInstance()`, `setOptions()` (removal targeted for v5.0).
- **v4.0:** `ParseOptions` pass-through getters (`getBannedChars`, `getSeparators`, `getUseWhitespaceAsSeparator`, `getLengthLimits`, `getAllowedWhitespace`) marked `@deprecated` — read the `public readonly` property instead; removal targeted for v5.0. (The `getMax*Length()` helpers stay — they read into `$lengthLimits`.)
- **v4.0:** `Parse::setLogger()` returns `void` via `LoggerAwareInterface`: a breaking change, not a deprecation.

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
