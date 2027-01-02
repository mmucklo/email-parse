# Formal models

Machine-checked models of the parser and its surroundings, and the exhaustive
bounded check run against the parser itself. None of them is part of the
package; only the drift tests for `lean/ParserModel.lean` and `z3/` run in CI.

What is proven about the parser itself is narrow: `lean/ParserModel.lean`
covers `parseSingle()` under `rfc5321()` for one ASCII address with no CFWS and
no angle-addr. On that scope it proves soundness for every input (whatever is
accepted is an RFC 5321 Mailbox) and the exact verdict for three address
shapes (below). `z3/` covers display names, `<...>`, whitespace and comments
under `rfc5322()`, on tokens rather than bytes. Not covered: groups, batches (`parseMultiple()`, `parseStream()`), the other
presets, and UTF-8. `bounded/` checks every input up to a fixed length, which
is testing, not proof.

In 3.10 the presets accept some input that 4.0 rejects, with a notice. The models describe the
rules as 4.0 has them, so the drift tests, `bounded/` and `klee/dump.php` set those options.

## `tla/`: Rector setter rewrite ownership (TLA+)

The 4.0 migration rule rewrites `$o->setX($v)` into `$o = $o->withX($v)`. That
is only safe when `$o` is the sole holder of a freshly created `ParseOptions`:
in 3.x a setter mutates an object others may share, while `withX()` returns a
copy. `RectorOwnership.tla` models programs of the form `pre; loop(body)` over
one variable, with fresh and shared assignments, setters, if/else branches and
eight ways the object can escape to another holder. It compares every holder's
observed configuration in the original and the rewritten run, for every branch
outcome.

- `Current.cfg` checks the ownership analysis the rule shipped with. TLC finds
  a counterexample in under a minute:

  ```php
  while (…) {
      if (…) { $o = $parser->getOptions(); } else { $o = new ParseOptions(); }
      $o->setBannedChars($x);   // rewritten, but $o may be the shared object
  }
  ```

- `Fixed.cfg` checks the corrected analysis (every escape kind disowns,
  branches meet, property receivers are never owned, a loop whose body escapes
  or reassigns from outside owns nothing). No error over all 354,482 programs
  at `MaxPre = 2, MaxBody = 2` (about 40 minutes), and `FixedRuleUseful` shows
  it still rewrites the plain `new` + setter case.

```bash
java -cp tla2tools.jar tla2sany.SANY RectorOwnership.tla
java -cp tla2tools.jar tlc2.TLC -workers auto -deadlock -config Fixed.cfg RectorOwnership.tla
```

## `lean/ParserModel.lean`: the parser under `rfc5321()` (Lean 4)

A transcription of the parser's state machine (`handleStateAddress`,
`handleAddressAt`, `handleAddressNonAtext`, `handleStateQuote`,
`handleStateSquareBracket`, the end of `parse()`, `addAddress`,
`validateLocalPart`, `validateDomainName`), each definition citing the
`Parse.php` lines it mirrors, against the RFC 5321 §4.1.2 `Mailbox` grammar.
Bytes outside the scope (space, tab, `(`, `<` outside quotes and literals;
bytes ≥ 0x80) give the verdict `outOfScope`.

Abstracted: the IP check in `addAddress` (filter_var and the global-range
test) is left open; the model's verdict there is "accept iff the IP check
passes". In the domain, idn_to_ascii() is replaced by "invalid", which is
what it yields for every ASCII byte that reaches it.

Proven for inputs of any length (`w` any input; `l`, `d` over atext and `.`;
`q` any RFC 5321 `*QcontentSMTP`; `ip` ASCII without `]`):

| Theorem | Statement |
|---|---|
| `sound` | Any `w` the model accepts is an RFC 5321 Mailbox; one it leaves to the IP check is a Mailbox given an IP check at least as strict as the §4.1.3 literal grammar. |
| `dot_mailbox` | The verdict on `l@d` is `dotVerdict l d`. |
| `dot_accept_iff` | `l@d` is accepted iff it is an RFC 5321 Mailbox, not a dotted quad, does not start with `/` or `\|`, has a dot in the domain, and is within the label (63), domain (255), local-part (64) and total (254) limits. |
| `dot_ip` | A dotted-quad domain goes to the IP check, though it is a valid RFC 5321 Domain. |
| `quoted_mailbox` | The verdict on `"q"@d` is `quotedVerdict q d`: accepted unless `q` is empty or a limit is exceeded, escaped quotes and backslashes included. |
| `lit_mailbox` | The verdict on `l@[ip]` is `litVerdict l ip`. |
| `lit_sound` | An accepted `l@[ip]` is an RFC 5321 Mailbox, given an IP check at least as strict as the §4.1.3 literal grammar. |
| `mixed_words_rejected`, `stray_angle_rejected` | `"a".b@a.co`, `b."a"@a.co`, `"a"."b"@a.co`, `a@b.co>` and `a@[1.1.1.1]>` are refused. |
| `leading_slash_rejected`, `empty_quoted_rejected`, `dotted_quad_to_ip` | `/a@b.co`, `""@a.co` and `a@10.0.0.1` are RFC 5321 Mailboxes the parser refuses. |

Drift check. `lean --run ParserModel.lean ParserModel.golden` writes the
model's verdict for about 315,000 inputs (every string of up to five bytes
over 12 bytes that reach different branches, plus local parts against fixed
domain shapes and quoted words). `tests/LeanModelDriftTest.php` replays them
against the real parser in about 4 seconds, without Lean. A change to either
side that alters a verdict fails the test until the model and the golden file
are updated. The model also agrees with the parser on every string of up to six
bytes over the same 12 bytes and up to seven over `a . @ " \ - >` (3.8 million
inputs), checked once.

`sound` is proven by an invariant over every prefix of the input: each
reachable state is rejected, out of scope, a local part already bound to be
refused at `@`, or one of the phases (atoms, quoted-string, after the quote,
domain, literal, after `]`) with the input read so far written out from the
stored fields. `finish` accepts only from the domain and after-`]` phases,
where that prefix is literally `local-part "@" domain`.

```bash
cd lean && lean ParserModel.lean                          # check the proofs
cd lean && lean --run ParserModel.lean ParserModel.golden # regenerate the golden file
```

## `z3/`: names, angle-addr and CFWS under `rfc5322()` (Z3)

`model.py` transcribes the state machine over ten tokens: atext, `.`, `@`, `<`,
`>`, space, and a whole quoted-string, empty quoted-string, comment or domain
literal. `grammar.py` holds RFC 5322 §3.4 `mailbox` twice: `must` without the
obsolete forms, `may` with §4.4 obs-local-part and obs-domain. Two properties:

- `sound`: whatever is accepted is in `may`. Text after whitespace that follows
  the address is ignored, as `parseSingle()` does with `allowTextAfterAddress`.
- `complete`: everything in `must` is accepted.

Both hold for inputs of any length: the model has finitely many states, and
`check.py search` visits every one reachable (10,948 model and grammar pairs).
They are statements about the verdict, not about which text ends up in which
field. Abstracted: the content of quoted-strings, comments and literals, domain
label rules, length limits, and `.` in a display name, which the parser rejects
by design.

Before the fixes in 3.10, `check.py bugs` listed inputs such as
`a@goo(c)gle.com` (accepted as `a@google.com`), and `prove` still failed once
everything up to six tokens was clean, which led to `<"" a@b>` and `<a (c)@b>`.

```bash
cd z3 && python3 check.py search        # both properties, about 40 seconds, no Z3
cd z3 && python3 check.py bugs 6        # list counterexamples (pip install z3-solver)
cd z3 && python3 check.py golden        # regenerate mailbox.golden
```

Drift check. `tests/Z3ModelDriftTest.php` replays the model's verdicts for all
111,110 inputs of up to five tokens. Before the last round of 3.10 fixes, every
input of six tokens and one input per reachable state and next token agreed too.

Alloy, Dafny and Rocq were tried on quoted-pair and nested-comment lexing, and
Bitwuzla on the `bugs` queries. None found a fault the others had not, so they
are not kept.

## `klee/`: every short input, byte by byte (KLEE)

`port.c` is a C port of `parseSingle()` under `rfc5322()`, down to the text of
`simpleAddress`, next to a reference that lexes the input forward by RFC 5322
§3.2 and applies the grammars of `z3/`. KLEE runs both on input whose bytes are
all unknown and reports any input where the parser accepts something outside the
grammar, rejects a valid mailbox, returns a different address, or accepts a
source route that is not a §4.4 obs-domain-list.

It found that a backslash let a control character into a comment. With that
fixed it reports nothing for any ASCII input of up to seven bytes, NUL and `[`
excluded. That is exhaustive testing of the port, not a proof for longer input.

There is no drift test in CI: after changing the parser, update the port and run
`compare`, which checks its verdict and address against the PHP parser on about
560,000 inputs.

```bash
klee/run.sh compare        # port against parser, needs gcc and php
klee/run.sh klee 6         # about 4 minutes; 7 bytes takes about 20
```

## `lean/Canonical.lean`: `canonical()` local-part quoting (Lean 4)

`Canonical.lean` models the quoted branch of `ParsedEmailAddress::canonical()`
(`'"' . addcslashes($local, '"\\') . '"'`) against the RFC 5322 §3.2.4
quoted-string grammar with the RFC 6532 §3.2 UTF-8 extension, and proves, for
inputs of any length:

| Theorem | Statement |
|---|---|
| `roundtrip` | Decoding the quoted form returns the local part. |
| `quote_inj` | Distinct local parts never share a quoted form. |
| `needs_quotable` | The precondition is necessary (CR has no quoted form). |
| `raw_breaks` | Quoting the still-escaped content, as 3.9 did, changes the mailbox. |
| `fixed_sound` | Quoting the decoded content, as 3.10 does, is always sound. |

`#print axioms` at the end of the file shows every theorem rests only on
Lean's standard axioms (`propext`, `Classical.choice`, `Quot.sound`), with no
`sorry`.

```bash
cd lean && lean Canonical.lean    # toolchain pinned in lean-toolchain
```
