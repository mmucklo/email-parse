# RFC Compliance Design Document

> **Companion documents:** [CHANGELOG.md](CHANGELOG.md) (per-version changes), [ROADMAP.md](ROADMAP.md) (planned work), [UPGRADE.md](UPGRADE.md) (migration between versions).

## Relevant Email Address RFCs

### Core Standards
- **RFC 822** (1982) - Original email format standard
- **RFC 2822** (2001) - Updated internet message format
- **RFC 5322** (2008) - Current internet message format standard
- **RFC 5321** (2008) - Simple Mail Transfer Protocol (defines Mailbox syntax)
- **RFC 3696** (2004) - Application Techniques for Checking and Transformation of Names (EID 1690: 254-octet total limit)

### Internationalization (EAI) Standards
- **RFC 6530** (2012) - Overview and Framework for Internationalized Email
- **RFC 6531** (2012) - SMTP Extension for Internationalized Email (enables UTF-8 when SMTPUTF8 is specified)
- **RFC 6532** (2012) - Internationalized Email Headers (allows UTF-8 in email headers and addresses)

### Domain Name Standards
- **RFC 1035** (1987) - Domain Names: Implementation and Specification (63-octet label limit, 255-octet domain)
- **RFC 1123** (1989) - Requirements for Internet Hosts (domain labels may start with digits)
- **RFC 5890-5893** (2010) - IDNA2008: Internationalized Domain Names in Applications

### Relevant Errata
- **RFC 5322 EID 3135** (held): quoted-string permits empty strings like `""@ietf.org`
- **RFC 5322 EID 4692** (held): qtext intentionally excludes SPACE (%d32)
- **RFC 5321 EID 4315** (held): IPv6 ABNF overly restrictive for some valid compressed forms
- **RFC 5321 EID 5414** (held): Quoted-string should require `1*QcontentSMTP` (non-empty)
- **RFC 3696 EID 1690** (verified): Total address length is 254 octets (256 path - 2 angle brackets)

---

## ParseOptions

Every validation rule is a boolean property of `ParseOptions`. Each RFC has a static factory method that returns a preset.

- `new ParseOptions()` — legacy v2.x behavior (default)
- `ParseOptions::rfc5321()` — Strict ASCII (RFC 5321 Mailbox syntax)
- `ParseOptions::rfc6531()` — Strict internationalized (RFC 6531/6532, full UTF-8 + NFC)
- `ParseOptions::rfc5322()` — RFC 5322 addr-spec (recommended)
- `ParseOptions::rfc2822()` — Maximum compatibility

Override any rule after creating a preset:

```php
$opts = ParseOptions::rfc6531()
    ->withRequireFqdn(false)
    ->withIncludeDomainAscii(false);
$parser = new Parse(null, $opts);
```

### Preset Comparison Table

`✓` = enabled (`true`), `·` = disabled (`false`).

| Rule                          | rfc5321 | rfc6531 | rfc5322 | rfc2822 | legacy |
|-------------------------------|:-------:|:-------:|:-------:|:-------:|:------:|
| `allowUtf8LocalPart`          |    ·    |    ✓    |    ·    |    ·    |   ✓    |
| `allowObsLocalPart`           |    ·    |    ·    |    ·    |    ✓    |   ·    |
| `allowQuotedString`           |    ✓    |    ✓    |    ✓    |    ✓    |   ✓    |
| `validateQuotedContent`       |    ✓    |    ✓    |    ·    |    ·    |   ·    |
| `rejectEmptyQuotedLocalPart`  |    ✓    |    ✓    |    ·    |    ·    |   ·    |
| `allowUtf8Domain`             |    ·    |    ✓    |    ·    |    ·    |   ✓    |
| `allowDomainLiteral`          |    ✓    |    ✓    |    ✓    |    ✓    |   ✓    |
| `requireFqdn`                 |    ✓    |    ✓    |    ·    |    ·    |   ·    |
| `validateIpGlobalRange`       |    ✓    |    ✓    |    ✓    |    ✓    |   ✓    |
| `rejectC0Controls`            |    ✓    |    ✓    |    ✓    |    ·    |   ·    |
| `rejectC1Controls`            |    ·    |    ✓    |    ·    |    ·    |   ·    |
| `applyNfcNormalization`       |    ·    |    ✓    |    ·    |    ·    |   ·    |
| `enforceLengthLimits`         |    ✓    |    ✓    |    ✓    |    ✓    |   ✓    |
| `includeDomainAscii`          |    ·    |    ✓    |    ·    |    ·    |   ·    |
| `strictIdna`                  |    ·    |    ✓    |    ·    |    ·    |   ·    |
| `allowObsRoute`               |    ·    |    ·    |    ✓    |    ✓    |   ·    |
| `rejectTrailingDot`           |    ✓    |    ✓    |    ✓    |    ·    |   ·    |
| `allowNameWithoutAngleAddr`   |    ·    |    ·    |    ·    |    ✓    |   ✓    |
| `allowTextAfterAddress`       |    ·    |    ·    |    ·    |    ·    |   ·    |

3.10 does not enforce five of these yet, unless the caller sets them: `allowUtf8Domain`,
`rejectTrailingDot`, `allowNameWithoutAngleAddr`, `allowTextAfterAddress`, and
`allowObsLocalPart` for `"a".b@example.com`. Where the preset would reject the address, the
parser accepts it as 3.9 did and raises a deprecation notice. 4.0 rejects it.

---

## Edge Cases and Considerations

### Address Parsing vs Email Message Handling
This library focuses on **email address parsing** (addr-spec: `local-part@domain`), not full email message handling. Some RFC requirements apply to SMTP transmission, message headers, or message bodies rather than address syntax validation.

### Length Limits
- All length limits in RFC 5321 are specified in **octets**, not characters
- For UTF-8 addresses, multi-byte characters count as multiple octets
- Example: A 3-byte UTF-8 character counts as 3 octets toward the 64-octet local-part limit

### Dot-Atom Restrictions (strict presets)
- No leading dots: `.user@example.com` is invalid
- No trailing dots: `user.@example.com` is invalid
- No consecutive dots: `user..name@example.com` is invalid
- `rfc2822()` accepts dots anywhere in the local part

### Case Sensitivity
- Local-part MUST be treated as case-sensitive per RFCs
- Domain names are case-insensitive per DNS standards

### Control Characters
- C0 control characters (U+0000-U+001F) prohibited per RFC 5321 §4.1.2
- C1 control characters (U+0080-U+009F) prohibited in UTF-8 addresses "by an obvious extension" (RFC 6530 §10.1)
- A CR or LF is rejected under every preset, in quoted strings and comments too, since it could start a new header line. The exception is a fold, CRLF before a space or tab, which is removed (RFC 5322 §2.2.3)
- Backspace (U+0008) explicitly prohibited in mailbox local-parts (RFC 6530 §10.1)

### Quoted-String vs Dot-Atom
- RFC 5322 recommends using dot-atom form when possible
- Quoted-strings required for: spaces, special chars not in atext
- Special characters requiring quoting: ( ) < > [ ] : ; @ \ , . "

### IDNA Domain Handling
- Domains with non-ASCII must use IDNA (RFC 5890/5891)
- Can be stored as U-labels (Unicode) or A-labels (punycode)
- Must convert to A-labels for DNS lookups
- Punycode discouraged when UTF-8 support available (RFC 6530)

### Context-Specific Rules (Not Address Parsing)
The following rules apply to email **transmission/headers** but not address **syntax parsing**:
- **SMTPUTF8 extension**: Required for SMTP transmission of UTF-8 addresses (RFC 6531 §3.1)
- **Header field encoding**: UTF-8 in header field values (RFC 6530 §7.2), but field names remain ASCII
- **Group syntax**: Allowed in From/Sender header fields (RFC 6854), not in addr-spec parsing
- **Line length**: 998 octets for message headers (RFC 6532), not relevant to address syntax

### Network Validation
RFC 5321 §2.3.5 requires a domain that resolves to MX or address records. The parser does not look it up.

---

## RFC Grammar Differences Explained

### 1. dot-atom vs obs-local-part (consecutive/leading/trailing dots)

```
; RFC 5322 §3.2.3 — STRICT: no leading, trailing, or consecutive dots
dot-atom-text = 1*atext *("." 1*atext)
; Valid:   user.name       (dot between atext groups)
; Invalid: .user  user.  user..name  (dot at boundary or consecutive)

; RFC 5322 §4.4 — obs-local-part: words joined by dots, with CFWS between them
obs-local-part = word *("." word)
word           = atom / quoted-string
atom           = [CFWS] 1*atext [CFWS]
; Valid:   "a".b  a . b   (quoted words, whitespace around a dot)
; Invalid: .user  user.  user..name  (a word is never empty)
```

The strict `dot-atom` rule says each segment between dots must have at least one character. The obsolete `obs-local-part` also allows quoted words and CFWS between the dots, but no empty word, so no RFC allows leading, trailing or consecutive dots. `allowObsLocalPart` accepts them anyway, because such addresses exist. RFC 5322 §4 says parsers MUST accept the obsolete forms and generators MUST NOT produce them.

### 2. RFC 5321 Mailbox vs RFC 5322 addr-spec

```
; RFC 5322 §3.4.1 — message header syntax (more permissive)
addr-spec    = local-part "@" domain
local-part   = dot-atom / quoted-string / obs-local-part
domain       = dot-atom / domain-literal / obs-domain

; RFC 5321 §4.1.2 — SMTP transport syntax (stricter)
Mailbox      = Local-part "@" ( Domain / address-literal )
Local-part   = Dot-string / Quoted-string    ; NO obs-local-part
Domain       = sub-domain *("." sub-domain)
sub-domain   = Let-dig [Ldh-str]             ; stricter than dot-atom
Ldh-str      = *( ALPHA / DIGIT / "-" ) Let-dig  ; must end with alphanumeric
```

RFC 5322 defines what can appear in email headers — it's intentionally permissive to handle legacy messages. RFC 5321 defines what SMTP servers actually accept — it's stricter. Key differences:

- **Domain labels**: RFC 5321 requires each label to start and end with alphanumeric (`Let-dig`)
- **No obsolete syntax**: RFC 5321 has NO `obs-local-part`
- **Quoted strings**: RFC 5321 uses `QcontentSMTP` (no CFWS wrappers)

The `rfc5321()` and `rfc6531()` presets follow RFC 5321 Mailbox syntax. The `rfc5322()` and `rfc2822()` presets follow RFC 5322 addr-spec.

### 3. qtext vs qtextSMTP (spaces in quoted strings)

```
; RFC 5322 §3.2.4 — qtext does NOT include space; quoted-string allows it as FWS
qtext         = %d33 / %d35-91 / %d93-126 / obs-qtext
quoted-string = [CFWS] DQUOTE *([FWS] qcontent) [FWS] DQUOTE [CFWS]

; RFC 5321 §4.1.2 — qtextSMTP DOES include space
qtextSMTP    = %d32-33 / %d35-91 / %d93-126

; Both allow backslash-escaped characters via quoted-pair:
quoted-pair     = "\" (VCHAR / WSP)       ; RFC 5322
quoted-pairSMTP = "\" %d32-126            ; RFC 5321
```

`"hello world"@example.com` is valid in both: RFC 5321 has the space in `qtextSMTP`, and RFC 5322 has it as FWS between the characters.

### 4. C0 vs C1 control characters

```
; C0 controls: U+0000-U+001F (ASCII control chars: NUL, TAB, LF, CR, etc.)
; Excluded from atext and qtextSMTP. RFC 5322 §4.1 obs-qtext and obs-ctext allow them,
; except NUL, CR and LF, for reading old messages.

; C1 controls: U+0080-U+009F (Latin-1 supplement control chars)
; Valid UTF-8 sequences but NOT meaningful characters.
; RFC 6530 §10.1 calls them prohibited "by an obvious extension" of RFC 5321.
```

`rejectC0Controls` rejects C0 controls; `rfc2822()` and the legacy defaults accept them in quoted strings and comments, except CR and LF. C1 controls are leftovers from Latin-1 encoding: valid UTF-8, but prohibited by RFC 6530. The `rejectC1Controls` rule handles this (enabled in `rfc6531()`, disabled in others).

### 5. IDNA: U-labels vs A-labels

```
; U-label: Unicode form — "münchen.de" (human-readable)
; A-label: ASCII/punycode form — "xn--mnchen-3ya.de" (DNS-compatible)

; RFC 6531 §3.3 extends RFC 5321 sub-domain:
;   sub-domain =/ U-label
```

Internationalized domain names have two representations. U-labels must be NFC-normalized and follow IDNA rules. The `includeDomainAscii` rule controls whether the A-label form appears in parsed output.

