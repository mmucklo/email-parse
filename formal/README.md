# Formal models

Machine-checked models of two pieces of the parser's surroundings, and the
exhaustive bounded check run against the parser itself. None of them is part
of the package or run in CI.

The parser's state machine has no formal model or proof. `bounded/` checks
it on every input up to a fixed length, which is testing, not proof: it says
nothing about longer inputs or characters outside its alphabets.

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

## `lean/`: `canonical()` local-part quoting (Lean 4)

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
