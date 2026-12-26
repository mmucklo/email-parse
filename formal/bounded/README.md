# Exhaustive bounded check

`check.php` feeds every string up to a fixed length over a small alphabet to
`parseSingle()` under each preset (legacy, `rfc5321()`, `rfc5322()`,
`rfc6531()`, `rfc2822()`). It is how the fixes in 3.10 were found.

This is testing, not proof. It covers every input in its bound and nothing
outside it: longer inputs, and characters not in the alphabet, are unchecked.

## Modes

- **`inv`**: invariants, on every preset.
  - `parse()`, `parseSingle()`, `parseMultiple()` and `parseStream()` agree.
  - A reused parser gives the same result as a fresh one (no carried state).
  - A valid address's `simpleAddress` re-parses to itself.
  - `canonical()` re-parses, names the same mailbox, and is idempotent.
  - Under `rfc5321()`, RFC 5321 §4.5.3.1 limits (254-octet path, 64-octet
    local part).
  - No exception escapes.
- **`oracle`**: compares acceptance under `rfc5321()` and `rfc5322()` with a
  regex built from the addr-spec grammar, without CFWS (RFC 5321 §4.1.2
  Dot-string / Quoted-string; RFC 5322 §3.4.1 with the §4.4 obs-local-part).
  `parser_only` means the parser accepted what the grammar rejects;
  `grammar_only` means the reverse.

## Alphabets

| | Characters | Use |
|---|---|---|
| `A` | `a 1 . @ " \ SP ( ) < > , [ ] : - é ! ;` | broad: comments, angle-addr, groups, UTF-8 |
| `B` | `a 1 . @ " \ [ ] - !` | addr-spec only (no WSP or parens), for `oracle` |
| `C` | `a 0 . @ " \ SP , < >` | `"0"` falsiness, batches, angle-addr |

## Running

```bash
composer install
PHP=php formal/bounded/run.sh inv A 4        # 8 shards by default
PHP=php formal/bounded/run.sh oracle B 6 16  # 16 shards
php formal/bounded/check.php inv C 3         # one process, raw JSON lines
```

`check.php` takes an optional sixth argument, the root of another checkout to
check (default: this one). It loads that root's `vendor/autoload.php` and
always takes `Email\` classes from that root's `src/`, even if `vendor/` is a
symlink to another checkout's.

## Results on 3.10

| Run | Inputs | Violations |
|---|---|---|
| `inv A 4` | 137,560 | 0 |
| `inv B 6` | 1,111,110 | 0 |
| `inv C 6` | 1,111,110 | 0 |
| `oracle B 6` | 1,111,110 | 13,134 `grammar_only`, 0 `parser_only` |

Within this bound the parser never accepts an address the grammar rejects.
It rejects some the grammar accepts, because the regex checks syntax only:

| Count | Code | Why the parser rejects it |
|---|---|---|
| 6,366 | `domain_contains_invalid_chars` | RFC 1035 §2.3.1 hostname letters, digits and hyphens (`a@!.a`) |
| 3,870 | `domain_label_starts_or_ends_with_hyphen` | RFC 1035 §2.3.1 (`a@aa-`) |
| 1,948 | `fqdn_required` | RFC 5321 §2.3.5 FQDN, `requireFqdn` in `rfc5321()` (`a@aaa`) |
| 686 | `invalid_ip_address` | RFC 5321 §4.1.3 address-literal must be an IP (`a@[1]`) |
| 218 | `missing_domain` | an empty literal `a@[]` |
| 46 | `empty_quoted_local_part`, `leading_dot`, `local_part_contains_invalid_chars` | an empty quoted word (`""@a`, `"".1@a`, `a.""@a`); undecided whether to accept |
