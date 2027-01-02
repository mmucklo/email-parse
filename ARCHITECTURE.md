# Parser Architecture

How `Email\Parse` turns a string into parsed addresses. [`DESIGN.md`](DESIGN.md)
covers what counts as valid, and why.

## Entry points

`parseSingle()`, `parseMultiple()` and `parseStream()` call `parse()`, so that a subclass that overrides it still takes effect. 4.0 ends that.
Every parse goes through the same steps:

1. With `lineBreakReplacement` set, `LineBreaks::replace()` patches the input. Then split it
   into characters, and create a `ParseContext` for this parse.
2. `parseCharacters()` reads them from left to right, and calls the handler of the
   current state. A handler can read ahead and returns the offset of the last
   character it used, so that a word is read in one call.
3. In state `END_ADDRESS`, `addAddress()` validates what was read and adds the
   result, and `resetAddress()` clears the context for the next address.
4. When an error was found, the rest of the entry is skipped.
5. `finishInput()` handles the address the input ended in and builds the result.

## States

The states are the `Parse::STATE_*` constants. `state` says what is being read. While that is
`ADDRESS`, `subState` says which part of the address: `START` (a name or a local
part; `<` or `@` decides), `LOCAL_PART`, `DOMAIN` or `AFTER_DOMAIN`.

```mermaid
stateDiagram-v2
    [*] --> TRIM
    TRIM --> ADDRESS: plain char, fall-through

    ADDRESS --> QUOTE: double-quote
    QUOTE --> ADDRESS: return
    ADDRESS --> COMMENT: open-paren
    COMMENT --> ADDRESS: return
    ADDRESS --> SQUARE_BRACKET: open-bracket
    SQUARE_BRACKET --> ADDRESS: return
    ADDRESS --> OBS_ROUTE: obs-route
    OBS_ROUTE --> ADDRESS: return

    ADDRESS --> SKIP_AHEAD: on invalid
    SKIP_AHEAD --> END_ADDRESS: next separator

    ADDRESS --> END_ADDRESS: separator / EOF
    END_ADDRESS --> TRIM: next address, resetAddress
    END_ADDRESS --> [*]: end of input
```

| State | Handler | Reads |
|---|---|---|
| `TRIM` | `handleStateTrim` | Whitespace and empty list entries before an address |
| `ADDRESS` | `handleStateAddress` | Names, local parts and domains |
| `QUOTE` | `handleStateQuote` | A quoted string |
| `COMMENT` | `handleStateComment` | A comment, which can hold others |
| `SQUARE_BRACKET` | `handleStateSquareBracket` | An address literal |
| `OBS_ROUTE` | `handleStateObsRoute` | A source route (`@a,@b:`) |
| `SKIP_AHEAD` | `handleStateSkipAhead` | The rest of a bad entry |

`handleStateAddress` has a handler for each kind of character:
`handleAddressAtext`, `handleAddressWhitespace`, `handleAddressDot`,
`handleAddressSeparator`, `handleAddressAt`, `handleAddressSpecial` (the other
ASCII specials) and `handleAddressNonAtext` (UTF-8 and everything else).

`SKIP_AHEAD` ends at the next separator outside quoted strings, comments and
domain literals, so that text inside them is never returned as an address. In a list, a
`"` that nothing closes is an ordinary character, and so is one that ends a word when the
next `"` starts one (`a@b.co", c@d.co, "E, F" <g@h.co>`). An unclosed comment takes the
rest of the list.

`isFold()` recognizes a fold (CRLF before a space or tab), in lists and in single addresses.
Any other CR or LF inside a quoted string or comment is an error, whatever the options.

## Validation

`addAddress()` checks, in this order, the domain, the structure, the local part,
the FQDN rule and the lengths. The first error is the one reported.
`localPartNormalizer` runs after the local part is accepted.

`isAllowed()` handles the rules that 4.0 enforces and 3.10 does not yet. While
`ParseOptions::isDeferred()` is true for a rule, an address that breaks it is accepted and
the rule is noted in `deferred_rules`. If the address turns out valid, `parse()` raises one
notice per rule when it ends.

## ParseContext

Each parse has its own `ParseContext`, so a `localPartNormalizer` callback can use
the parser that called it. It holds two kinds of field:

- **Input and configuration**, set once: `chars`, `separators`, `options`, …
- **The current address**, cleared by `resetAddress()`: what was read so far, and
  flags for what a later character decides. A new field of this kind must be
  cleared there too, or it leaks into the next address of a list.

The snake_case names are those of the output array; 4.0 uses camelCase.

The rules of a running parse do not change. If a callback calls `setOptions()`, the
new options apply to the next parse.

## Tests

`tests/testspec.yml` lists inputs and exact results. `composer quality` fails when
a method gets more complex, and the CI benchmarks compare speed with the base branch.
