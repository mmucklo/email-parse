/-!
# `Parse::parseSingle()` under `ParseOptions::rfc5321()`, single address

A transcription of the parser's state machine (src/Parse.php at commit c7a5a3a)
for one address with no CFWS and no angle-addr, against RFC 5321 §4.1.2
`Mailbox`.

Scope. ASCII input. A space, tab, `(` or `<` read outside a quoted-string or
domain literal while the address is still valid is out of scope (CFWS,
comments, angle-addr); so is any byte ≥ 0x80. Once the address is invalid the
parser only skips to the end, so the verdict is `reject` whatever follows.

Abstracted. The IP check in `addAddress()` (filter_var plus the global-range
test) is the parameter `ipOk`; the model returns `acceptIfIp ip` where the
parser's verdict is "accept iff that check passes". In the domain,
`handleAddressNonAtext()` asks idn_to_ascii() about a non-atext byte; for every
ASCII byte that reaches it the parser then rejects (checked byte by byte), so
the model rejects there.

Results, for inputs of any length (`l`, `d` over atext and `.`; `q` RFC 5321
`*QcontentSMTP`; `ip` ASCII without `]`):
* `dot_mailbox`    : verdict on `l "@" d` is `dotVerdict l d`.
* `dot_accept_iff` : accepted ⇔ RFC 5321 Mailbox ∧ not a dotted quad ∧ no
                     leading `/` or `|` ∧ FQDN ∧ label/domain/local/total
                     length limits.
* `dot_ip`         : a dotted-quad domain goes to the IP check, yet is a valid
                     RFC 5321 Domain.
* `quoted_mailbox` : verdict on `"q" "@" d` is `quotedVerdict q d`: every RFC
                     quoted local part is accepted unless empty or too long.
* `lit_mailbox`    : verdict on `l "@" "[" ip "]"` is `litVerdict l ip`.
* `lit_sound`      : an accepted literal address is an RFC 5321 Mailbox when
                     the IP check is at least as strict as the literal grammar.
* `not_sound`      : in general acceptance is not sound: `"a".b@a.co`
                     (`mixed_words_accepted`) and `a@b.co>`
                     (`stray_angle_accepted`) are accepted.
* `leading_slash_rejected`, `empty_quoted_rejected`, `dotted_quad_to_ip`:
  valid RFC 5321 Mailboxes the parser refuses or leaves to the IP check.

`main` writes the golden file the PHP drift test (tests/LeanModelDriftTest.php)
replays, so the model and the parser cannot diverge unnoticed.
-/

namespace Mailbox

/-! ## Character classes -/

def isAlpha (c : Char) : Bool := (65 ≤ c.toNat && c.toNat ≤ 90) || (97 ≤ c.toNat && c.toNat ≤ 122)
def isDigit (c : Char) : Bool := 48 ≤ c.toNat && c.toNat ≤ 57
def atextSpecials : List Char :=
  ['!', '#', '$', '%', '&', '\'', '*', '+', '-', '/', '=', '?', '^', '_', '`', '{', '|', '}', '~']
/-- RFC 5321 §4.1.2 / RFC 5322 §3.2.3 atext; also the parser's
    `[A-Za-z0-9_\-!#$%&'*+\/=?^`{|}~]`. -/
def isAtext (c : Char) : Bool := isAlpha c || isDigit c || atextSpecials.contains c
/-- RFC 5321 §4.1.2 Let-dig. -/
def letDig (c : Char) : Bool := isAlpha c || isDigit c
def ldh (c : Char) : Bool := letDig c || c == '-'

/-- `explode()`: split on a separator, keeping empty fields. -/
def splitOn (sep : Char) : List Char → List (List Char)
  | [] => [[]]
  | c :: cs =>
    if c == sep then [] :: splitOn sep cs
    else match splitOn sep cs with
      | [] => [[c]]
      | p :: ps => (c :: p) :: ps

/-! ## Specification: RFC 5321 §4.1.2 Mailbox -/

/-- Atom = 1*atext -/
def atom (s : List Char) : Bool := !s.isEmpty && s.all isAtext
/-- Dot-string = Atom *("." Atom) -/
def dotString (s : List Char) : Bool := (splitOn '.' s).all atom
/-- qtextSMTP = %d32-33 / %d35-91 / %d93-126 -/
def qtextSMTP (c : Char) : Bool :=
  (32 ≤ c.toNat && c.toNat ≤ 33) || (35 ≤ c.toNat && c.toNat ≤ 91) || (93 ≤ c.toNat && c.toNat ≤ 126)
/-- *QcontentSMTP, QcontentSMTP = qtextSMTP / quoted-pairSMTP,
    quoted-pairSMTP = %d92 %d32-126 -/
def qcontent : List Char → Bool
  | [] => true
  | '\\' :: c :: r => (32 ≤ c.toNat && c.toNat ≤ 126) && qcontent r
  | c :: r => qtextSMTP c && qcontent r
/-- Quoted-string = DQUOTE *QcontentSMTP DQUOTE -/
def quotedString : List Char → Bool
  | '"' :: r => r.getLast? == some '"' && qcontent r.dropLast
  | _ => false
/-- Local-part = Dot-string / Quoted-string -/
def localPart (s : List Char) : Bool := dotString s || quotedString s
/-- sub-domain = Let-dig [Ldh-str], Ldh-str = *( ALPHA / DIGIT / "-" ) Let-dig -/
def subDomain : List Char → Bool
  | [] => false
  | c :: r => letDig c && r.all ldh && r.getLast?.all letDig
/-- Domain = sub-domain *("." sub-domain) -/
def domain (s : List Char) : Bool := (splitOn '.' s).all subDomain
/-- address-literal = "[" ( IPv4- / IPv6- / General-address-literal ) "]";
    the bracketed grammar is the parameter `litOk`. -/
def addressLiteral (litOk : List Char → Bool) : List Char → Bool
  | '[' :: r => r.getLast? == some ']' && litOk r.dropLast
  | _ => false

/-- Every way to write `w` as `l ++ '@' :: d`. -/
def atSplits : List Char → List (List Char × List Char)
  | [] => []
  | c :: cs =>
    (if c == '@' then [([], cs)] else []) ++ (atSplits cs).map fun (l, d) => (c :: l, d)

/-- Mailbox = Local-part "@" ( Domain / address-literal ) -/
def mailbox (litOk : List Char → Bool) (w : List Char) : Bool :=
  (atSplits w).any fun (l, d) => localPart l && (domain d || addressLiteral litOk d)

/-! ## Model of the parser -/

inductive Verdict
  | accept
  | reject
  /-- Valid iff the parser's IP check accepts this literal. -/
  | acceptIfIp (ip : List Char)
  | outOfScope
  deriving DecidableEq, Repr

/-- `$ctx->state`: STATE_ADDRESS (STATE_TRIM behaves the same for the first
    in-scope byte), STATE_QUOTE, STATE_SQUARE_BRACKET. -/
inductive Mode | addr | quote | bracket
  deriving DecidableEq, Repr

/-- `$ctx->subState`: STATE_START, STATE_DOMAIN, STATE_AFTER_DOMAIN.
    STATE_LOCAL_PART is entered only at `<`, out of scope. -/
inductive Sub | start | domain | afterDomain
  deriving DecidableEq, Repr

/-- The `ParseContext` fields this path reads, plus the previous byte and the
    run of backslashes before the current byte (handleStateQuote counts it
    backwards over `$ctx->chars`). -/
structure St where
  mode : Mode := .addr
  sub : Sub := .start
  bad : Bool := false          -- invalid
  oos : Bool := false          -- left the modelled scope
  prev : Option Char := none   -- $prevChar
  bs : Nat := 0                -- backslashes immediately before this byte
  orig : Bool := false         -- original_address !== ''
  at_ : List Char := []        -- address_temp
  atq : Bool := false          -- address_temp_quoted
  qt : List Char := []         -- quote_temp
  lpp : List Char := []        -- local_part_parsed
  lpq : Bool := false          -- local_part_quoted
  aq : Bool := false           -- after_closing_quote
  abq : Bool := false          -- atom_before_quote
  lld : Bool := false          -- local_leading_dot
  sp : Bool := false           -- special_char_in_substate !== null
  dom : List Char := []        -- domain
  ip : List Char := []         -- ip
  deriving Repr

/-- Move a just-closed quoted word onto address_temp (inlined several times in
    handleStateAddress, handleAddressNonAtext). -/
def flushQt (s : St) : St :=
  if s.qt.isEmpty then s else { s with at_ := s.at_ ++ s.qt, atq := true, qt := [] }

/-- handleAddressAt(), Parse.php 935-1017, with allowObsLocalPart = false,
    rejectC0Controls = true, allowObsRoute = false, no comment, no angle-addr. -/
def stepAt (s : St) : St :=
  let hq := !s.qt.isEmpty || s.atq || s.lpq
  if s.sub == .domain || s.sub == .afterDomain || s.sp || s.abq then { s with bad := true }
  else if hq && s.lld then { s with bad := true }
  else if hq && s.prev == some '.' then { s with bad := true }
  else
    let s := { s with sub := .domain }
    let s := if !s.at_.isEmpty && !s.qt.isEmpty then flushQt s else s
    if !s.qt.isEmpty then { s with lpp := s.lpp ++ s.qt, qt := [], lpq := true }
    else if !s.at_.isEmpty then { s with lpp := s.at_, at_ := [], lpq := s.atq, atq := false }
    else s

/-- handleStateAddress(), Parse.php 584-791, plus handleAddressNonAtext(),
    1023-1096, for an ASCII byte. Separators: `,` (single mode: invalid). -/
def stepAddr (s : St) (c : Char) : St :=
  let s := { s with orig := true }
  -- after_closing_quote (RFC 5322 §3.2.4: a quoted-string is a whole word)
  if s.aq && (c == '"' || isAtext c) then { s with bad := true } else
  let s := { s with aq := false }
  if c == '(' || c == ' ' || c == '\t' || c == '<' then { s with oos := true }
  else if c == ',' then { s with bad := true }
  else if c == '>' then
    if s.sub == .domain || (s.sub == .afterDomain && (!s.dom.isEmpty || !s.ip.isEmpty))
    then { s with sub := .afterDomain } else { s with bad := true }
  else if c == '"' then
    if s.sub != .start then { s with bad := true }
    else { s with abq := s.abq || (!s.at_.isEmpty && s.at_.getLast? != some '.'), mode := .quote }
  else if c == '@' then stepAt s
  else if c == '[' then
    if s.sub != .domain || !s.dom.isEmpty || !s.ip.isEmpty then { s with bad := true }
    else { s with mode := .bracket }
  else if c == '.' then
    if s.prev == some '.' then { s with bad := true }
    else match s.sub with
      | .start =>
        let s := if s.at_.isEmpty && s.qt.isEmpty then { s with lld := true } else s
        let s := flushQt s
        { s with at_ := s.at_ ++ ['.'] }
      | .domain => { s with dom := s.dom ++ ['.'] }
      | .afterDomain => { s with bad := true }
  else if isAtext c then
    if (c == '/' || c == '|') && s.lpp.isEmpty && s.at_.isEmpty && s.qt.isEmpty then { s with bad := true }
    else if s.sub == .domain then { s with dom := s.dom ++ [c] }
    else let s := flushQt s; { s with at_ := s.at_ ++ [c] }
  else match s.sub with
    | .start => let s := flushQt s; { s with sp := true, at_ := s.at_ ++ [c] }
    | _ => { s with bad := true }

/-- handleStateQuote(), Parse.php 1141-1180, rejectC0Controls = true. -/
def stepQuote (s : St) (c : Char) : St :=
  let s := { s with orig := true }
  if c == '"' then
    if s.bs % 2 == 1 then { s with qt := s.qt ++ ['"'] }
    else { s with mode := .addr, lpq := true, aq := true }
  else if c != '\t' && (c.toNat < 32 || c.toNat == 127) then { s with bad := true }
  else { s with qt := s.qt ++ [c] }

/-- handleStateSquareBracket(), Parse.php 1101-1110. -/
def stepBracket (s : St) (c : Char) : St :=
  let s := { s with orig := true }
  if c == ']' then { s with sub := .afterDomain, mode := .addr } else { s with ip := s.ip ++ [c] }

/-- One iteration of the loop in parse(), Parse.php 390-465. -/
def step (s : St) (c : Char) : St :=
  if s.bad || s.oos then s
  else if 128 ≤ c.toNat then { s with oos := true }
  else
    let s' := match s.mode with
      | .addr => stepAddr s c
      | .quote => stepQuote s c
      | .bracket => stepBracket s c
    { s' with prev := some c, bs := if c == '\\' then s.bs + 1 else 0 }

/-- `/^\d+\.\d+\.\d+\.\d+$/` (addAddress, Parse.php 1296-1300). The domain
    never holds a newline here, so PCRE's `$`-before-final-newline is moot. -/
def dottedQuad (s : List Char) : Bool :=
  match splitOn '.' s with
  | [a, b, c, d] => [a, b, c, d].all fun p => !p.isEmpty && p.all isDigit
  | _ => false

/-- validateDomainName(), Parse.php 1787-1815 (ASCII input, default limits). -/
def validDomainName (d : List Char) : Bool :=
  d.length ≤ 255 && (splitOn '.' d).all fun p =>
    p.length ≤ 63 && !p.isEmpty && p.all ldh && p.head? != some '-' && p.getLast? != some '-'

/-- `/^[atext]+(?:\.[atext]+)*$/`; the flag says the last byte was atext. -/
def reDotAtom : Bool → List Char → Bool
  | ok, [] => ok
  | ok, c :: r => if isAtext c then reDotAtom true r else if c == '.' && ok then reDotAtom false r else false

/-- The validateQuotedContent loop of validateLocalPart(), Parse.php 1600-1639. -/
def quotedContentOk : List Char → Bool
  | [] => true
  | ['\\'] => false
  | '\\' :: c :: r => (32 ≤ c.toNat && c.toNat ≤ 126) && quotedContentOk r
  | c :: r => !(c.toNat ≤ 31 || c.toNat == 34 || c.toNat == 92 || 127 ≤ c.toNat) && quotedContentOk r

/-- validateLocalPart(), Parse.php 1578-1706, rfc5321() options, ASCII. -/
def localOk (lpp : List Char) (lpq : Bool) : Bool :=
  if lpq then !lpp.isEmpty && quotedContentOk lpp
  else !lpp.any (fun c => c.toNat ≤ 31) && reDotAtom false lpp

/-- The FQDN check, Parse.php 1474-1482: first dot neither absent, first nor last. -/
def fqdnOk (d : List Char) : Bool :=
  match d.findIdx? (· == '.') with
  | none => false
  | some k => k != 0 && k + 1 != d.length

/-- End of input in parse(), Parse.php 467-529, then addAddress(), 1290-1533,
    with rfc5321(): allowDomainLiteral, rejectTrailingDot, requireFqdn,
    enforceLengthLimits (64 / 254 / 63), no UTF-8, no normalizer. -/
def finish (s : St) : Verdict :=
  if s.oos then .outOfScope
  else if s.bad || s.mode != .addr || !s.at_.isEmpty || !s.qt.isEmpty then .reject
  else if !s.orig || (s.lpp.isEmpty && !s.lpq) then .reject
  else
    let (dom, ip) := if dottedQuad s.dom then ([], s.dom) else (s.dom, s.ip)
    if !ip.isEmpty && !dom.isEmpty then .reject
    else if ip.isEmpty && dom.getLast? == some '.' then .reject
    else if !dom.isEmpty && !validDomainName dom then .reject
    else
      -- `$ctx->ip ? '['.$ctx->ip.']' : $ctx->domain`: "0" is falsy in PHP
      let dp := if !ip.isEmpty && ip != ['0'] then '[' :: ip ++ [']'] else dom
      if dp.isEmpty then .reject
      else if !localOk s.lpp s.lpq then .reject
      else if !dom.isEmpty && !fqdnOk dom then .reject
      else
        let lw := s.lpp.length + (if s.lpq then 2 else 0)
        if 64 < lw || 254 < lw + 1 + dp.length then .reject
        else if !ip.isEmpty then .acceptIfIp ip
        else .accept

def run (w : List Char) : St := w.foldl step {}

/-- The model: the parser's verdict for `w`. -/
def model (w : List Char) : Verdict := finish (run w)

end Mailbox

/-! # Proofs -/

set_option linter.unusedSimpArgs false

namespace Mailbox

/-- Bytes of an unquoted local part or a hostname: atext and `.`. -/
def localChar (c : Char) : Bool := isAtext c || c == '.'
def runFrom (s : St) (w : List Char) : St := w.foldl step s

theorem run_eq (w : List Char) : run w = runFrom {} w := rfl

theorem runFrom_append (s : St) (a b : List Char) : runFrom s (a ++ b) = runFrom (runFrom s a) b := by
  simp [runFrom, List.foldl_append]

theorem runFrom_bad (s : St) (w : List Char) (h : s.bad = true) : runFrom s w = s := by
  induction w with
  | nil => rfl
  | cons c r ih => simp [runFrom, List.foldl, step, h] at *; exact ih

theorem ne_of_class {p : Char → Bool} {c x : Char} (h : p c = true) (hx : p x = false) : c ≠ x := by
  rintro rfl; simp_all

/-- Rejected while in scope: the final verdict is `reject`. -/
def rej (s : St) : Prop := s.bad = true ∧ s.oos = false

theorem runFrom_rej (s : St) (w : List Char) (h : rej s) : runFrom s w = s := runFrom_bad s w h.1

theorem atext_range {c : Char} (h : isAtext c = true) : 33 ≤ c.toNat ∧ c.toNat < 128 := by
  unfold isAtext isAlpha isDigit at h
  simp only [Bool.or_eq_true, Bool.and_eq_true, decide_eq_true_eq] at h
  rcases h with ((h | h) | h) | h
  · omega
  · omega
  · omega
  · simp [atextSpecials] at h
    rcases h with rfl|rfl|rfl|rfl|rfl|rfl|rfl|rfl|rfl|rfl|rfl|rfl|rfl|rfl|rfl|rfl|rfl|rfl|rfl <;> decide

theorem atext_lt {c : Char} (h : isAtext c = true) : c.toNat < 128 := (atext_range h).2

theorem atext_facts {c : Char} (h : isAtext c = true) :
    ¬ 128 ≤ c.toNat ∧ c ≠ '(' ∧ c ≠ ' ' ∧ c ≠ '\t' ∧ c ≠ '<' ∧ c ≠ ',' ∧ c ≠ '>' ∧ c ≠ '"' ∧
    c ≠ '@' ∧ c ≠ '[' ∧ c ≠ '.' ∧ c ≠ '\\' ∧ c ≠ ']' :=
  ⟨by have := atext_lt h; omega, ne_of_class h (by decide), ne_of_class h (by decide),
   ne_of_class h (by decide), ne_of_class h (by decide), ne_of_class h (by decide),
   ne_of_class h (by decide), ne_of_class h (by decide), ne_of_class h (by decide),
   ne_of_class h (by decide), ne_of_class h (by decide), ne_of_class h (by decide),
   ne_of_class h (by decide)⟩

@[simp] theorem getLast?_cons_concat (a c : Char) (q : List Char) :
    (a :: (q ++ [c])).getLast? = some c := by
  rw [← List.cons_append, List.getLast?_concat]

/-- State after an unquoted local-part prefix `p` (atext and dots). -/
def L (p : List Char) : St :=
  { prev := p.getLast?, orig := !p.isEmpty, at_ := p, lld := p.head? == some '.' }

theorem stepL_atext (p : List Char) (c : Char) (hc : isAtext c = true)
    (h : ¬ (p = [] ∧ (c = '/' ∨ c = '|'))) : step (L p) c = L (p ++ [c]) := by
  obtain ⟨h1, h2, h3, h4, h5, h6, h7, h8, h9, h10, h11, h12, h13⟩ := atext_facts hc
  cases p with
  | nil =>
    simp at h
    simp [step, stepAddr, L, flushQt, h1, h2, h3, h4, h5, h6, h7, h8, h9, h10, h11, h12, hc, h]
  | cons a q =>
    simp [step, stepAddr, L, flushQt, h1, h2, h3, h4, h5, h6, h7, h8, h9, h10, h11, h12, hc]

theorem stepL_slash (c : Char) (h : c = '/' ∨ c = '|') : rej (step (L []) c) := by
  rcases h with rfl | rfl <;> exact ⟨by decide, by decide⟩

theorem stepL_dot (p : List Char) (h : p.getLast? ≠ some '.') : step (L p) '.' = L (p ++ ['.']) := by
  cases p with
  | nil => rfl
  | cons a q => simp [step, stepAddr, L, flushQt, h]

theorem stepL_dd (p : List Char) (h : p.getLast? = some '.') : rej (step (L p) '.') := by
  constructor <;> simp [step, stepAddr, L, h]

/-- No two adjacent dots. -/
def noDD : List Char → Bool
  | a :: b :: r => !(a == '.' && b == '.') && noDD (b :: r)
  | _ => true

theorem noDD_snoc (p : List Char) (c : Char) :
    noDD (p ++ [c]) = (noDD p && !(p.getLast? == some '.' && c == '.')) := by
  induction p with
  | nil => simp [noDD]
  | cons a t ih =>
    cases t with
    | nil => simp [noDD]
    | cons b r =>
      simp only [List.cons_append, noDD] at ih ⊢
      rw [ih]; simp [List.getLast?_cons_cons, Bool.and_assoc]

theorem noDD_cons_snoc (a c : Char) (q : List Char) :
    noDD (a :: (q ++ [c])) = (noDD (a :: q) && !((a :: q).getLast? == some '.' && c == '.')) :=
  noDD_snoc (a :: q) c

theorem noDD_prefix (a b : List Char) (h : noDD (a ++ b) = true) : noDD a = true := by
  induction a with
  | nil => rfl
  | cons x t ih =>
    cases t with
    | nil => rfl
    | cons y r =>
      simp only [List.cons_append, noDD, Bool.and_eq_true] at h ih ⊢
      exact ⟨h.1, ih h.2⟩

def good (q : List Char) : Bool := noDD q && q.head? != some '/' && q.head? != some '|'

theorem good_prefix (a b : List Char) (h : good (a ++ b) = true) : good a = true := by
  cases a with
  | nil => simp [good, noDD]
  | cons x t =>
    simp only [good, Bool.and_eq_true, bne_iff_ne, ne_eq, List.cons_append, List.head?_cons] at h ⊢
    exact ⟨⟨noDD_prefix (x :: t) b h.1.1, h.1.2⟩, h.2⟩

/-- One local-part byte from a good prefix: either the prefix stays good and the
    state is `L`, or the parser has rejected. -/
theorem stepL (p : List Char) (c : Char) (hc : localChar c = true) (hp : good p = true) :
    (good (p ++ [c]) = true ∧ step (L p) c = L (p ++ [c])) ∨
    (good (p ++ [c]) = false ∧ rej (step (L p) c)) := by
  have hpd : noDD p = true := by simp [good] at hp; exact hp.1.1
  by_cases hdot : c = '.'
  · subst hdot
    by_cases hl : p.getLast? = some '.'
    · right; refine ⟨?_, stepL_dd p hl⟩; simp [good, noDD_snoc, hl]
    · left; refine ⟨?_, stepL_dot p hl⟩
      cases p with
      | nil => decide
      | cons a q => simp [good] at hp; simp [good, noDD_cons_snoc, hl, hp]
  · have ha : isAtext c = true := by simp [localChar, hdot] at hc; exact hc
    by_cases hs : p = [] ∧ (c = '/' ∨ c = '|')
    · right; obtain ⟨rfl, h⟩ := hs; refine ⟨?_, stepL_slash c h⟩
      rcases h with rfl | rfl <;> decide
    · left; refine ⟨?_, stepL_atext p c ha hs⟩
      cases p with
      | nil => simp at hs; simp [good, noDD, hs]
      | cons a q => simp [good] at hp; simp [good, noDD_cons_snoc, hdot, hp]

theorem runL (l p : List Char) (hl : l.all localChar = true) (hp : good p = true) :
    (good (p ++ l) = true ∧ runFrom (L p) l = L (p ++ l)) ∨
    (good (p ++ l) = false ∧ rej (runFrom (L p) l)) := by
  induction l generalizing p with
  | nil => left; simp [runFrom, hp]
  | cons c r ih =>
    simp only [List.all_cons, Bool.and_eq_true] at hl
    have e : p ++ c :: r = (p ++ [c]) ++ r := by simp
    rcases stepL p c hl.1 hp with ⟨hg, hs⟩ | ⟨hg, hs⟩
    · have := ih (p ++ [c]) hl.2 hg
      simp only [runFrom, List.foldl_cons] at this ⊢
      rw [hs, e]; exact this
    · right; refine ⟨?_, ?_⟩
      · rw [e]; cases h : good ((p ++ [c]) ++ r)
        · rfl
        · rw [good_prefix _ _ h] at hg; exact absurd hg (by simp)
      · have := runFrom_rej _ r hs
        simp only [runFrom, List.foldl_cons] at this ⊢; rw [this]; exact hs

/-! ### Dot-separated strings -/

theorem splitOn_ne_nil (c : Char) (s : List Char) : splitOn c s ≠ [] := by
  cases s with
  | nil => simp [splitOn]
  | cons a r =>
    simp only [splitOn]; split
    · simp
    · split <;> simp

/-- `^[q]+(?:\.[q]+)*$` for a byte class `q` without `.`; `b`: last byte was in `q`. -/
def reDot (q : Char → Bool) : Bool → List Char → Bool
  | ok, [] => ok
  | ok, c :: r => if q c then reDot q true r else if c == '.' && ok then reDot q false r else false

theorem reDotAtom_eq (b : Bool) (s : List Char) : reDotAtom b s = reDot isAtext b s := by
  induction s generalizing b with
  | nil => rfl
  | cons c r ih => simp only [reDotAtom, reDot, ih]

def fieldsOk (q : Char → Bool) (b : Bool) : List (List Char) → Bool
  | f :: r => (b || !f.isEmpty) && f.all q && r.all (fun p => !p.isEmpty && p.all q)
  | [] => false

theorem fieldsOk_false (q : Char → Bool) (l : List (List Char)) (hl : l ≠ []) :
    fieldsOk q false l = l.all (fun p => !p.isEmpty && p.all q) := by
  cases l with
  | nil => exact absurd rfl hl
  | cons f r => simp [fieldsOk, Bool.and_assoc]

/-- The regex matches exactly the strings whose dot-separated fields are all
    non-empty runs of `q`. -/
theorem reDot_split (q : Char → Bool) (hq : q '.' = false) (b : Bool) (s : List Char) :
    reDot q b s = fieldsOk q b (splitOn '.' s) := by
  induction s generalizing b with
  | nil => simp [reDot, splitOn, fieldsOk]
  | cons c r ih =>
    have hne := splitOn_ne_nil '.' r
    by_cases hc : q c = true
    · have hcd : c ≠ '.' := by rintro rfl; simp [hq] at hc
      simp only [reDot, hc, ite_true, ih true, splitOn, beq_iff_eq, hcd, ite_false]
      cases h : splitOn '.' r with
      | nil => exact absurd h hne
      | cons f rs => simp [fieldsOk, hc]
    · by_cases hd : c = '.'
      · subst hd
        simp only [reDot, hq, splitOn, beq_self_eq_true, ite_true, Bool.true_and]
        cases b with
        | false => simp [fieldsOk]
        | true =>
          simp only [ih false, Bool.false_or]
          cases h : splitOn '.' r with
          | nil => exact absurd h hne
          | cons f rs => simp [fieldsOk]
      · have hb : (c == '.') = false := by simp [hd]
        simp only [reDot, hc, Bool.false_eq_true, ite_false, hb, Bool.false_and, splitOn]
        cases h : splitOn '.' r with
        | nil => exact absurd h hne
        | cons f rs => simp [fieldsOk, hc]

/-- What a match of `reDot` guarantees about dot placement. -/
theorem reDot_dots (q : Char → Bool) (hq : q '.' = false) (b : Bool) (s : List Char)
    (h : reDot q b s = true) :
    noDD s = true ∧ (s = [] → b = true) ∧ s.getLast? ≠ some '.' ∧ (b = false → s.head? ≠ some '.') := by
  induction s generalizing b with
  | nil => simp [reDot] at h; simp [noDD, h]
  | cons c r ih =>
    by_cases hc : q c = true
    · have hcd : c ≠ '.' := by rintro rfl; simp [hq] at hc
      simp only [reDot, hc, ite_true] at h
      obtain ⟨h1, h2, h3, -⟩ := ih true h
      refine ⟨?_, by simp, ?_, by simp [hcd]⟩
      · cases r with
        | nil => rfl
        | cons d r' => simp only [noDD, Bool.and_eq_true]; exact ⟨by simp [hcd], h1⟩
      · cases r with
        | nil => simp [hcd]
        | cons d r' => rw [List.getLast?_cons_cons]; exact h3
    · by_cases hd : c = '.'
      · subst hd
        cases b with
        | false => simp [reDot, hq] at h
        | true =>
          simp only [reDot, hq, Bool.false_eq_true, ite_false, beq_self_eq_true, Bool.and_self,
            ite_true] at h
          obtain ⟨h1, h2, h3, h4⟩ := ih false h
          cases r with
          | nil => exact absurd (h2 rfl) (by simp)
          | cons d r' =>
            refine ⟨?_, by simp, ?_, by simp⟩
            · simp only [noDD, Bool.and_eq_true]
              refine ⟨?_, h1⟩
              have : d ≠ '.' := by simpa using h4 rfl
              simp [this]
            · rw [List.getLast?_cons_cons]; exact h3
      · simp [reDot, hc, hd] at h

theorem all_and {α} (l : List α) (f g : α → Bool) :
    l.all (fun x => f x && g x) = (l.all f && l.all g) := by
  induction l with
  | nil => rfl
  | cons a t ih => simp only [List.all_cons, ih]; cases f a <;> cases g a <;> simp

theorem letDig_iff (c : Char) : (ldh c && c != '-') = letDig c := by
  unfold ldh; cases h : letDig c
  · simp
  · have : c ≠ '-' := ne_of_class (p := letDig) h (by decide)
    simp [this]

/-- validateDomainName's per-label test is RFC 5321 sub-domain plus the
    63-octet label limit. -/
theorem label_ok (p : List Char) :
    (p.length ≤ 63 && !p.isEmpty && p.all ldh && p.head? != some '-' && p.getLast? != some '-') =
    (subDomain p && decide (p.length ≤ 63)) := by
  cases p with
  | nil => simp [subDomain]
  | cons c r =>
    simp only [subDomain, List.all_cons, List.head?_cons, List.isEmpty_cons, Bool.not_false,
      Bool.and_true]
    have hc : (ldh c && (some c != some '-')) = letDig c := by
      rw [← letDig_iff]; simp [bne]
    cases r with
    | nil =>
      simp only [List.getLast?_singleton, List.all_nil, Bool.and_true, List.getLast?_nil,
        Option.all_none]
      rw [← hc]; cases ldh c <;> cases decide ((c :: []).length ≤ 63) <;> simp
    | cons d r' =>
      rw [List.getLast?_cons_cons]
      have hl : (d :: r').getLast? = some ((d :: r').getLast (by simp)) := List.getLast?_eq_some_getLast _
      rw [hl]
      have hmem : (d :: r').getLast (by simp) ∈ d :: r' := List.getLast_mem _
      cases hall : (d :: r').all ldh
      · simp
      · have hx : ldh ((d :: r').getLast (by simp)) = true := (List.all_eq_true.mp hall) _ hmem
        have hx' := letDig_iff ((d :: r').getLast (by simp))
        rw [hx] at hx'
        simp only [Option.all_some, Bool.and_true]
        rw [← hc, ← hx']
        generalize (d :: r').getLast _ = x
        cases h1 : ldh c <;> cases h2 : (c == '-') <;> cases h3 : (x == '-') <;>
          cases h4 : decide ((c :: d :: r').length ≤ 63) <;> simp_all [bne]

/-- The parser's dot-atom regex (validateLocalPart) is RFC 5321 Dot-string. -/
theorem dotString_eq (l : List Char) : dotString l = reDotAtom false l := by
  rw [reDotAtom_eq, reDot_split isAtext (by decide) false l, dotString,
    fieldsOk_false _ _ (splitOn_ne_nil _ _)]
  rfl

theorem dotString_dots (l : List Char) (h : dotString l = true) : noDD l = true ∧ l ≠ [] := by
  rw [dotString_eq, reDotAtom_eq] at h
  obtain ⟨h1, h2, -, -⟩ := reDot_dots isAtext (by decide) false l h
  exact ⟨h1, fun e => absurd (h2 e) (by simp)⟩

theorem subDomain_ldh (p : List Char) (h : subDomain p = true) : (!p.isEmpty && p.all ldh) = true := by
  cases p with
  | nil => simp [subDomain] at h
  | cons c r =>
    simp only [subDomain, Bool.and_eq_true] at h
    simp only [List.isEmpty_cons, Bool.not_false, List.all_cons, Bool.true_and, Bool.and_eq_true]
    exact ⟨by unfold ldh; simp [h.1.1], h.1.2⟩

theorem all_imp {α} (l : List α) (f g : α → Bool) (hfg : ∀ x, f x = true → g x = true)
    (h : l.all f = true) : l.all g = true := by
  simp only [List.all_eq_true] at *; exact fun x hx => hfg x (h x hx)

theorem dots_of_fields (q : Char → Bool) (hq : q '.' = false) (d : List Char)
    (h : (splitOn '.' d).all (fun p => !p.isEmpty && p.all q) = true) :
    noDD d = true ∧ d ≠ [] ∧ d.getLast? ≠ some '.' := by
  have hr : reDot q false d = true := by
    rw [reDot_split q hq false d, fieldsOk_false _ _ (splitOn_ne_nil _ _)]; exact h
  obtain ⟨h1, h2, h3, -⟩ := reDot_dots q hq false d hr
  exact ⟨h1, fun e => absurd (h2 e) (by simp), h3⟩

theorem domain_dots (d : List Char) (h : domain d = true) :
    noDD d = true ∧ d ≠ [] ∧ d.getLast? ≠ some '.' :=
  dots_of_fields ldh (by decide) d (all_imp _ _ _ subDomain_ldh h)

/-- Label and total-length limits (RFC 1035 §2.3.4, RFC 5321 §4.5.3.1.2). -/
def labelsOk (d : List Char) : Bool :=
  decide (d.length ≤ 255) && (splitOn '.' d).all (fun p => decide (p.length ≤ 63))

theorem validDomainName_eq (d : List Char) : validDomainName d = (domain d && labelsOk d) := by
  have : (fun p : List Char => p.length ≤ 63 && !p.isEmpty && p.all ldh && p.head? != some '-' &&
      p.getLast? != some '-') = (fun p => subDomain p && decide (p.length ≤ 63)) := funext label_ok
  unfold validDomainName labelsOk domain
  rw [this, all_and]
  cases decide (d.length ≤ 255) <;> cases (splitOn '.' d).all subDomain <;> simp

theorem dottedQuad_facts (d : List Char) (h : dottedQuad d = true) :
    noDD d = true ∧ d ≠ [] ∧ d ≠ ['0'] ∧ domain d = true := by
  unfold dottedQuad at h
  split at h
  · rename_i a b c e he
    have hf : (splitOn '.' d).all (fun p => !p.isEmpty && p.all isDigit) = true := by rw [he]; exact h
    obtain ⟨h1, h2, -⟩ := dots_of_fields isDigit (by decide) d hf
    refine ⟨h1, h2, ?_, ?_⟩
    · rintro rfl; simp [splitOn] at he
    · unfold domain; rw [he]; rw [he] at hf
      simp only [List.all_cons, List.all_nil, Bool.and_true, Bool.and_eq_true] at hf ⊢
      have sd : ∀ p : List Char, (!p.isEmpty && p.all isDigit) = true → subDomain p = true := by
        intro p hp
        cases p with
        | nil => simp at hp
        | cons x t =>
          simp only [List.isEmpty_cons, Bool.not_false, List.all_cons, Bool.true_and,
            Bool.and_eq_true] at hp
          have dl : ∀ y, isDigit y = true → letDig y = true := fun y hy => by simp [letDig, hy]
          have dh : ∀ y, isDigit y = true → ldh y = true := fun y hy => by simp [ldh, dl y hy]
          simp only [subDomain, dl x hp.1, Bool.true_and, Bool.and_eq_true]
          refine ⟨all_imp _ _ _ dh hp.2, ?_⟩
          cases hl : t.getLast? with
          | none => rfl
          | some z =>
            have hz : z ∈ t := List.mem_of_getLast? hl
            exact dl z ((List.all_eq_true.mp hp.2) z hz)
      have sd' : ∀ p : List Char, ((!p.isEmpty) = true ∧ p.all isDigit = true) → subDomain p = true :=
        fun p hp => sd p (by simp only [Bool.and_eq_true]; exact hp)
      exact ⟨sd' _ hf.1, sd' _ hf.2.1, sd' _ hf.2.2.1, sd' _ hf.2.2.2⟩
  · simp at h

/-! ### The domain phase -/

/-- State after `local-part "@" d` with the local part stored as `lp`. -/
def D (lp : List Char) (lq lld : Bool) (d : List Char) : St :=
  { sub := .domain, prev := some (d.getLast?.getD '@'), orig := true, lpp := lp, lpq := lq,
    lld := lld, dom := d }

theorem stepL_at (p : List Char) : step (L p) '@' = D p false (p.head? == some '.') [] := by
  cases p with
  | nil => rfl
  | cons a q => simp [step, stepAt, stepAddr, L, D, flushQt]

@[simp] theorem getLast?_snoc_getD (d : List Char) (c x : Char) : (d ++ [c]).getLast?.getD x = c := by
  simp [List.getLast?_concat]

theorem stepD_atext (lp : List Char) (lq lld : Bool) (d : List Char) (c : Char)
    (hc : isAtext c = true) (h : lp ≠ [] ∨ ¬ (c = '/' ∨ c = '|')) :
    step (D lp lq lld d) c = D lp lq lld (d ++ [c]) := by
  obtain ⟨h1, h2, h3, h4, h5, h6, h7, h8, h9, h10, h11, h12, h13⟩ := atext_facts hc
  have hs : ¬ ((c = '/' ∨ c = '|') ∧ lp = []) := by
    rintro ⟨a, b⟩; rcases h with h | h
    · exact h b
    · exact h a
  simp only [step, D, stepAddr]
  simp [h1, h2, h3, h4, h5, h6, h7, h8, h9, h10, h11, h12, hc, flushQt, hs, List.getLast?_concat]

theorem stepD_slash (lq lld : Bool) (d : List Char) (c : Char) (h : c = '/' ∨ c = '|') :
    rej (step (D [] lq lld d) c) := by
  rcases h with rfl | rfl <;> constructor <;> simp [step, D, stepAddr, isAtext, atextSpecials]

theorem prevD_ne (d : List Char) : (some (d.getLast?.getD '@') == some '.') = (d.getLast? == some '.') := by
  cases h : d.getLast? <;> simp

theorem stepD_dot (lp : List Char) (lq lld : Bool) (d : List Char) (h : d.getLast? ≠ some '.') :
    step (D lp lq lld d) '.' = D lp lq lld (d ++ ['.']) := by
  have : (d.getLast?.getD '@') ≠ '.' := by
    cases e : d.getLast? with
    | none => simp
    | some x => rw [e] at h; simp at h ⊢; exact h
  simp [step, D, stepAddr, this, List.getLast?_concat]

theorem stepD_dd (lp : List Char) (lq lld : Bool) (d : List Char) (h : d.getLast? = some '.') :
    rej (step (D lp lq lld d) '.') := by
  constructor <;> simp [step, D, stepAddr, h]

theorem runD (lp : List Char) (lq lld : Bool) (l q : List Char) (hl : l.all localChar = true)
    (hq : noDD q = true) (hlp : lp ≠ []) :
    (noDD (q ++ l) = true ∧ runFrom (D lp lq lld q) l = D lp lq lld (q ++ l)) ∨
    (noDD (q ++ l) = false ∧ rej (runFrom (D lp lq lld q) l)) := by
  induction l generalizing q with
  | nil => left; simp [runFrom, hq]
  | cons c r ih =>
    simp only [List.all_cons, Bool.and_eq_true] at hl
    have e : q ++ c :: r = (q ++ [c]) ++ r := by simp
    have step1 : (noDD (q ++ [c]) = true ∧ step (D lp lq lld q) c = D lp lq lld (q ++ [c])) ∨
        (noDD (q ++ [c]) = false ∧ rej (step (D lp lq lld q) c)) := by
      by_cases hd : c = '.'
      · subst hd
        by_cases hl' : q.getLast? = some '.'
        · right; exact ⟨by simp [noDD_snoc, hl'], stepD_dd lp lq lld q hl'⟩
        · left; exact ⟨by simp [noDD_snoc, hl', hq], stepD_dot lp lq lld q hl'⟩
      · have ha : isAtext c = true := by simp [localChar, hd] at hl; exact hl.1
        left; exact ⟨by simp [noDD_snoc, hq, hd], stepD_atext lp lq lld q c ha (Or.inl hlp)⟩
    rcases step1 with ⟨hg, hs⟩ | ⟨hg, hs⟩
    · have := ih (q ++ [c]) hl.2 hg
      simp only [runFrom, List.foldl_cons] at this ⊢
      rw [hs, e]; exact this
    · right; refine ⟨?_, ?_⟩
      · rw [e]; cases h : noDD ((q ++ [c]) ++ r)
        · rfl
        · rw [noDD_prefix _ _ h] at hg; exact absurd hg (by simp)
      · have := runFrom_rej _ r hs
        simp only [runFrom, List.foldl_cons] at this ⊢; rw [this]; exact hs

/-- With an empty unquoted local part the domain phase changes nothing that
    could make the address valid. -/
theorem runD_empty (lq lld : Bool) (l q : List Char) (hl : l.all localChar = true) :
    rej (runFrom (D [] lq lld q) l) ∨ runFrom (D [] lq lld q) l = D [] lq lld (q ++ l) := by
  induction l generalizing q with
  | nil => right; simp [runFrom]
  | cons c r ih =>
    simp only [List.all_cons, Bool.and_eq_true] at hl
    have e : q ++ c :: r = (q ++ [c]) ++ r := by simp
    have step1 : rej (step (D [] lq lld q) c) ∨ step (D [] lq lld q) c = D [] lq lld (q ++ [c]) := by
      by_cases hd : c = '.'
      · subst hd
        by_cases hl' : q.getLast? = some '.'
        · left; exact stepD_dd _ _ _ q hl'
        · right; exact stepD_dot _ _ _ q hl'
      · have ha : isAtext c = true := by simp [localChar, hd] at hl; exact hl.1
        by_cases hs : c = '/' ∨ c = '|'
        · left; exact stepD_slash _ _ q c hs
        · right; exact stepD_atext _ _ _ q c ha (Or.inr hs)
    rcases step1 with hs | hs
    · left; have := runFrom_rej _ r hs
      simp only [runFrom, List.foldl_cons] at this ⊢; rw [this]; exact hs
    · have := ih (q ++ [c]) hl.2
      simp only [runFrom, List.foldl_cons] at this ⊢
      rw [hs, e]; exact this

/-! ### Out-of-scope and rejection are sticky -/

theorem finish_rej (s : St) (h : rej s) : finish s = .reject := by
  simp [finish, h.1, h.2]

theorem localChar_noC0 (l : List Char) (h : l.all localChar = true) :
    l.any (fun c => decide (c.toNat ≤ 31)) = false := by
  induction l with
  | nil => rfl
  | cons c r ih =>
    simp only [List.all_cons, Bool.and_eq_true] at h
    simp only [List.any_cons, ih h.2, Bool.or_false, decide_eq_false_iff_not, Nat.not_le]
    by_cases hd : c = '.'
    · subst hd; decide
    · have ha : isAtext c = true := by simp [localChar, hd] at h; exact h.1
      have := (atext_range ha).1; omega

/-! ## Theorem 1: unquoted local part, hostname or dotted-quad domain -/

/-- What the parser decides for `l "@" d`, in RFC terms. Beyond RFC 5321
    `Dot-string "@" Domain`: a leading `/` or `|` is refused, the domain needs
    a dot (`requireFqdn`), labels ≤ 63 and domain ≤ 255 octets, local part
    ≤ 64 and address ≤ 254 octets; a dotted quad is read as an address
    literal and left to the IP check. -/
def dotVerdict (l d : List Char) : Verdict :=
  if dotString l && l.head? != some '/' && l.head? != some '|' && decide (l.length ≤ 64) then
    if dottedQuad d then (if l.length + d.length + 3 ≤ 254 then .acceptIfIp d else .reject)
    else if domain d && fqdnOk d && labelsOk d && decide (l.length + d.length + 1 ≤ 254) then .accept
    else .reject
  else .reject

theorem localOk_unquoted (l : List Char) (hl : l.all localChar = true) :
    localOk l false = dotString l := by
  simp [localOk, localChar_noC0 l hl, dotString_eq]

theorem finishD (l d : List Char) (lld : Bool) (hl : l.all localChar = true) (hg : good l = true)
    (hne : l ≠ []) (hd : noDD d = true) :
    finish (D l false lld d) = dotVerdict l d := by
  have h1 : (l.head? != some '/') = true := by
    simp only [good, Bool.and_eq_true] at hg; exact hg.1.2
  have h2 : (l.head? != some '|') = true := by
    simp only [good, Bool.and_eq_true] at hg; exact hg.2
  have hloc := localOk_unquoted l hl
  have hle : ¬ l.isEmpty = true := by simpa using hne
  unfold dotVerdict
  rw [h1, h2]
  simp only [Bool.and_true]
  cases hq : dottedQuad d with
  | true =>
    obtain ⟨-, hdn, hd0, -⟩ := dottedQuad_facts d hq
    have hde : ¬ d.isEmpty = true := by simpa using hdn
    simp [finish, D, hq, hle, hde, hd0, hloc]
    cases dotString l <;> simp
    all_goals (try omega)
    all_goals (repeat' split) <;> first | rfl | omega
  | false =>
    simp only [Bool.false_eq_true, ite_false]
    cases hdom : domain d with
    | true =>
      obtain ⟨-, hdn, hlast⟩ := domain_dots d hdom
      have hde : ¬ d.isEmpty = true := by simpa using hdn
      simp [finish, D, hq, hle, hde, hlast, hloc, validDomainName_eq, hdom]
      cases dotString l <;> cases fqdnOk d <;> cases labelsOk d <;> simp
      all_goals (try omega)
      all_goals (repeat' split) <;> first | rfl | omega
    | false =>
      simp only [Bool.false_and, Bool.and_false, Bool.false_eq_true, ite_false, ite_self]
      simp only [finish, D, hq, validDomainName_eq, hdom]
      by_cases hde : d = []
      · subst hde; simp
      · have : ¬ d.isEmpty = true := by simpa using hde
        simp [this, hdom]

/-- **Theorem 1.** For every unquoted local part `l` and domain `d` over atext
    and `.`, of any length, the parser's verdict on `l "@" d` is `dotVerdict`. -/
theorem dot_mailbox (l d : List Char) (hl : l.all localChar = true) (hd : d.all localChar = true) :
    model (l ++ '@' :: d) = dotVerdict l d := by
  have e : l ++ '@' :: d = (l ++ ['@']) ++ d := by simp
  rw [model, run_eq, e, runFrom_append, runFrom_append]
  have e0 : ({} : St) = L [] := rfl
  rw [e0]
  rcases runL l [] hl (by decide) with ⟨hg, hr⟩ | ⟨hg, hr⟩
  · simp only [List.nil_append] at hg hr
    rw [hr]
    have h1 : runFrom (L l) ['@'] = D l false (l.head? == some '.') [] := stepL_at l
    rw [h1]
    by_cases hne : l = []
    · subst hne
      have hv : dotVerdict [] d = .reject := by simp [dotVerdict, dotString, splitOn, atom]
      rw [hv]
      rcases runD_empty false _ d [] hd with h | h
      · exact finish_rej _ h
      · rw [h]; simp [finish, D]
    · rcases runD l false (l.head? == some '.') d [] hd rfl hne with ⟨hdd, h⟩ | ⟨hdd, h⟩
      · simp only [List.nil_append] at hdd h; rw [h]; exact finishD l d _ hl hg hne hdd
      · rw [finish_rej _ h]
        simp only [List.nil_append] at hdd
        have hq : dottedQuad d = false := by
          cases hq : dottedQuad d
          · rfl
          · rw [(dottedQuad_facts d hq).1] at hdd; exact absurd hdd (by simp)
        have hdom : domain d = false := by
          cases hdom : domain d
          · rfl
          · rw [(domain_dots d hdom).1] at hdd; exact absurd hdd (by simp)
        simp [dotVerdict, hq, hdom]
  · rw [runFrom_rej _ _ hr, runFrom_rej _ _ hr, finish_rej _ hr]
    simp only [List.nil_append] at hg
    unfold dotVerdict
    cases hds : dotString l
    · simp
    · have hn := (dotString_dots l hds).1
      unfold good at hg; rw [hn] at hg
      cases h1 : (l.head? != some '/') <;> cases h2 : (l.head? != some '|') <;> simp_all

/-! ### Theorem 1 against the RFC grammar -/

theorem atSplits_noAt (d : List Char) (h : d.all (· != '@') = true) : atSplits d = [] := by
  induction d with
  | nil => rfl
  | cons c r ih =>
    simp only [List.all_cons, Bool.and_eq_true, bne_iff_ne, ne_eq] at h
    simp [atSplits, h.1, ih h.2]

theorem atSplits_one (l d : List Char) (hl : l.all (· != '@') = true) (hd : d.all (· != '@') = true) :
    atSplits (l ++ '@' :: d) = [(l, d)] := by
  induction l with
  | nil => simp [atSplits, atSplits_noAt d hd]
  | cons c r ih =>
    simp only [List.all_cons, Bool.and_eq_true, bne_iff_ne, ne_eq] at hl
    simp [atSplits, hl.1, ih hl.2]

theorem localChar_noAt (l : List Char) (h : l.all localChar = true) : l.all (· != '@') = true :=
  all_imp _ _ _ (fun c hc => by
    by_cases hd : c = '.'
    · subst hd; decide
    · have ha : isAtext c = true := by simp [localChar, hd] at hc; exact hc
      simp [(atext_facts ha).2.2.2.2.2.2.2.2.1]) h

theorem localChar_head (l : List Char) (h : l.all localChar = true) (x : Char) (hx : localChar x = false) :
    l.head? ≠ some x := by
  cases l with
  | nil => simp
  | cons c r =>
    simp only [List.all_cons, Bool.and_eq_true] at h
    simp only [List.head?_cons, ne_eq, Option.some.injEq]
    rintro rfl; simp [hx] at h

/-- For an unquoted local part and a hostname, the RFC 5321 grammar reduces to
    `Dot-string "@" Domain`. -/
theorem mailbox_dot (litOk : List Char → Bool) (l d : List Char) (hl : l.all localChar = true)
    (hd : d.all localChar = true) :
    mailbox litOk (l ++ '@' :: d) = (dotString l && domain d) := by
  rw [mailbox, atSplits_one l d (localChar_noAt l hl) (localChar_noAt d hd)]
  have hq : quotedString l = false := by
    cases l with
    | nil => rfl
    | cons c r =>
      have := localChar_head (c :: r) hl '"' (by decide)
      simp only [List.head?_cons, ne_eq, Option.some.injEq] at this
      simp [quotedString, this]
  have ha : addressLiteral litOk d = false := by
    cases d with
    | nil => rfl
    | cons c r =>
      have := localChar_head (c :: r) hd '[' (by decide)
      simp only [List.head?_cons, ne_eq, Option.some.injEq] at this
      simp [addressLiteral, this]
  simp [localPart, hq, ha]

/-- **Theorem 1, accept case.** The parser accepts `l "@" d` exactly when it is
    an RFC 5321 Mailbox and passes the parser's extra checks. -/
theorem dot_accept_iff (litOk : List Char → Bool) (l d : List Char) (hl : l.all localChar = true)
    (hd : d.all localChar = true) :
    model (l ++ '@' :: d) = .accept ↔
      mailbox litOk (l ++ '@' :: d) = true ∧ dottedQuad d = false ∧
      l.head? ≠ some '/' ∧ l.head? ≠ some '|' ∧ fqdnOk d = true ∧ labelsOk d = true ∧
      l.length ≤ 64 ∧ l.length + d.length + 1 ≤ 254 := by
  rw [dot_mailbox l d hl hd, mailbox_dot litOk l d hl hd, dotVerdict]
  constructor
  · intro h
    split at h
    · rename_i h1
      simp only [Bool.and_eq_true, bne_iff_ne, ne_eq, decide_eq_true_eq] at h1
      split at h
      · split at h <;> cases h
      · rename_i hq
        split at h
        · rename_i h2
          simp only [Bool.and_eq_true, decide_eq_true_eq] at h2
          simp only [Bool.not_eq_true] at hq
          exact ⟨by simp [h1.1.1.1, h2.1.1.1], hq, h1.1.1.2, h1.1.2, h2.1.1.2, h2.1.2, h1.2, h2.2⟩
        · cases h
    · cases h
  · rintro ⟨hm, hq, h1, h2, hf, hlab, hl64, hlen⟩
    simp only [Bool.and_eq_true] at hm
    simp [hm.1, hm.2, hq, h1, h2, hf, hlab, hl64, hlen]

/-- **Theorem 1, IP case.** A dotted-quad domain goes to the IP check; it is
    always a valid RFC 5321 Domain, so a failed IP check rejects a valid Mailbox. -/
theorem dot_ip (litOk : List Char → Bool) (l d ip : List Char) (hl : l.all localChar = true)
    (hd : d.all localChar = true) (h : model (l ++ '@' :: d) = .acceptIfIp ip) :
    ip = d ∧ dottedQuad d = true ∧ mailbox litOk (l ++ '@' :: d) = true := by
  rw [dot_mailbox l d hl hd, dotVerdict] at h
  rw [mailbox_dot litOk l d hl hd]
  split at h
  · rename_i h1
    simp only [Bool.and_eq_true] at h1
    split at h
    · rename_i hq
      split at h
      · cases h; exact ⟨rfl, hq, by simp [h1.1.1.1, (dottedQuad_facts d hq).2.2.2]⟩
      · cases h
    · split at h <;> cases h
  · cases h

/-- **Soundness on this shape.** Whatever the parser accepts here is an RFC 5321
    Mailbox. -/
theorem dot_sound (litOk : List Char → Bool) (l d : List Char) (hl : l.all localChar = true)
    (hd : d.all localChar = true) (h : model (l ++ '@' :: d) = .accept) :
    mailbox litOk (l ++ '@' :: d) = true :=
  ((dot_accept_iff litOk l d hl hd).mp h).1

/-! ## Divergences from RFC 5321 (concrete inputs) -/

/-- A quoted word joined to an atom by a dot (RFC 5322 §4.4 obs-local-part) is
    accepted under rfc5321(), whose grammar has no such form. -/
theorem mixed_words_accepted (litOk : List Char → Bool) :
    model "\"a\".b@a.co".toList = .accept ∧ mailbox litOk "\"a\".b@a.co".toList = false :=
  ⟨by decide, rfl⟩

/-- A `>` after the domain, with no `<`, is accepted (as are several). -/
theorem stray_angle_accepted (litOk : List Char → Bool) :
    model "a@b.co>".toList = .accept ∧ mailbox litOk "a@b.co>".toList = false ∧
    model "a@b.co>>".toList = .accept :=
  ⟨by decide, rfl, by decide⟩

/-- So acceptance is not sound with respect to RFC 5321 Mailbox. -/
theorem not_sound (litOk : List Char → Bool) :
    ∃ w, model w = .accept ∧ mailbox litOk w = false :=
  ⟨_, mixed_words_accepted litOk⟩

/-- A leading `/` or `|` is refused although both are atext. -/
theorem leading_slash_rejected (litOk : List Char → Bool) :
    model "/a@b.co".toList = .reject ∧ mailbox litOk "/a@b.co".toList = true ∧
    model "|a@b.co".toList = .reject ∧ mailbox litOk "|a@b.co".toList = true :=
  ⟨by decide, rfl, by decide, rfl⟩

/-- An empty Quoted-string is a valid RFC 5321 local part; rfc5321() refuses it
    (rejectEmptyQuotedLocalPart). -/
theorem empty_quoted_rejected (litOk : List Char → Bool) :
    model "\"\"@a.co".toList = .reject ∧ mailbox litOk "\"\"@a.co".toList = true :=
  ⟨by decide, rfl⟩

/-- A dotted quad is a valid RFC 5321 Domain, but the parser reads it as an
    address literal and applies the IP check, which refuses 10.0.0.1 (not in
    the global range). -/
theorem dotted_quad_to_ip (litOk : List Char → Bool) :
    model "a@10.0.0.1".toList = .acceptIfIp "10.0.0.1".toList ∧
    mailbox litOk "a@10.0.0.1".toList = true :=
  ⟨by decide, rfl⟩

/-! ## Theorem 3: unquoted local part, address literal -/

/-- Inside `[...]` after `lp "@"`, having read `ip`. -/
def B (lp : List Char) (lld : Bool) (ip : List Char) (bs : Nat) : St :=
  { mode := .bracket, sub := .domain, prev := some (ip.getLast?.getD '['), bs := bs, orig := true,
    lpp := lp, lld := lld, ip := ip }

/-- After the closing `]`. -/
def A (lp : List Char) (lld : Bool) (ip : List Char) : St :=
  { sub := .afterDomain, prev := some ']', orig := true, lpp := lp, lld := lld, ip := ip }

theorem stepD_open (lp : List Char) (lld : Bool) : step (D lp false lld []) '[' = B lp lld [] 0 := by
  simp [step, D, B, stepAddr, isAtext, isAlpha, isDigit, atextSpecials]

theorem stepB (lp : List Char) (lld : Bool) (ip : List Char) (bs : Nat) (c : Char)
    (hc : (c != ']' && decide (c.toNat < 128)) = true) :
    step (B lp lld ip bs) c = B lp lld (ip ++ [c]) (if c == '\\' then bs + 1 else 0) := by
  simp only [Bool.and_eq_true, bne_iff_ne, ne_eq, decide_eq_true_eq] at hc
  have : ¬ 128 ≤ c.toNat := by omega
  simp [step, B, stepBracket, hc.1, this, List.getLast?_concat]

theorem stepB_close (lp : List Char) (lld : Bool) (ip : List Char) (bs : Nat) :
    step (B lp lld ip bs) ']' = A lp lld ip := by
  simp [step, B, A, stepBracket]

theorem runB (lp : List Char) (lld : Bool) (ip acc : List Char) (bs : Nat)
    (h : ip.all (fun c => c != ']' && decide (c.toNat < 128)) = true) :
    ∃ bs', runFrom (B lp lld acc bs) ip = B lp lld (acc ++ ip) bs' := by
  induction ip generalizing acc bs with
  | nil => exact ⟨bs, by simp [runFrom]⟩
  | cons c r ih =>
    simp only [List.all_cons, Bool.and_eq_true] at h
    obtain ⟨bs', e⟩ := ih (acc ++ [c]) _ h.2
    refine ⟨bs', ?_⟩
    simp only [runFrom, List.foldl_cons] at e ⊢
    rw [stepB lp lld acc bs c (by simp only [Bool.and_eq_true]; exact h.1)]
    simpa using e

/-- What the parser decides for `l "@" "[" ip "]"`: a Dot-string with the same
    extra checks as Theorem 1, a non-empty literal that is not `0` (PHP reads
    "0" as false), the length limits, then the IP check. -/
def litVerdict (l ip : List Char) : Verdict :=
  if dotString l && l.head? != some '/' && l.head? != some '|' && decide (l.length ≤ 64) &&
      !ip.isEmpty && ip != ['0'] && decide (l.length + ip.length + 3 ≤ 254)
  then .acceptIfIp ip else .reject

/-- **Theorem 3.** For every unquoted local part `l` over atext and `.` and
    every literal body `ip` without `]` (ASCII), of any length. -/
theorem lit_mailbox (l ip : List Char) (hl : l.all localChar = true)
    (hip : ip.all (fun c => c != ']' && decide (c.toNat < 128)) = true) :
    model (l ++ '@' :: '[' :: ip ++ [']']) = litVerdict l ip := by
  have e : l ++ '@' :: '[' :: ip ++ [']'] = (l ++ ['@']) ++ ['['] ++ ip ++ [']'] := by simp
  rw [model, run_eq, e, runFrom_append, runFrom_append, runFrom_append, runFrom_append]
  have e0 : ({} : St) = L [] := rfl
  rw [e0]
  rcases runL l [] hl (by decide) with ⟨hg, hr⟩ | ⟨hg, hr⟩
  · simp only [List.nil_append] at hg hr
    rw [hr]
    have h1 : runFrom (L l) ['@'] = D l false (l.head? == some '.') [] := stepL_at l
    have h2 : runFrom (D l false (l.head? == some '.') []) ['['] = B l (l.head? == some '.') [] 0 :=
      stepD_open l _
    rw [h1, h2]
    obtain ⟨bs', h3⟩ := runB l (l.head? == some '.') ip [] 0 hip
    rw [h3]
    have h4 : runFrom (B l (l.head? == some '.') ([] ++ ip) bs') [']'] = A l (l.head? == some '.') ip := by
      simp only [List.nil_append]; exact stepB_close _ _ _ _
    rw [h4]
    by_cases hne : l = []
    · subst hne; simp [finish, A, litVerdict, dotString, splitOn, atom]
    · have h1' : (l.head? != some '/') = true := by
        simp only [good, Bool.and_eq_true] at hg; exact hg.1.2
      have h2' : (l.head? != some '|') = true := by
        simp only [good, Bool.and_eq_true] at hg; exact hg.2
      have hloc := localOk_unquoted l hl
      have hle : ¬ l.isEmpty = true := by simpa using hne
      simp only [finish, A, litVerdict, h1', h2', hloc, hle, dottedQuad, splitOn]
      by_cases hi : ip = []
      · subst hi; simp
      · have hie : ¬ ip.isEmpty = true := by simpa using hi
        by_cases h0 : ip = ['0']
        · subst h0; simp
        · simp [hie, h0]
          cases dotString l <;> simp <;> (repeat' split) <;> first | rfl | omega
  · rw [runFrom_rej _ _ hr, runFrom_rej _ _ hr, runFrom_rej _ _ hr, runFrom_rej _ _ hr, finish_rej _ hr]
    simp only [List.nil_append] at hg
    unfold litVerdict
    cases hds : dotString l
    · simp
    · have hn := (dotString_dots l hds).1
      unfold good at hg; rw [hn] at hg
      cases h1 : (l.head? != some '/') <;> cases h2 : (l.head? != some '|') <;> simp_all

/-- Against the grammar: with the parser's IP check at least as strict as the
    RFC 5321 §4.1.3 literal grammar, an accepted literal address is an RFC 5321
    Mailbox. -/
theorem lit_sound (ipOk litOk : List Char → Bool) (hip_lit : ∀ x, ipOk x = true → litOk x = true)
    (l ip : List Char) (hl : l.all localChar = true)
    (hip : ip.all (fun c => c != ']' && decide (c.toNat < 128)) = true) (hat : ip.all (· != '@') = true)
    (h : model (l ++ '@' :: '[' :: ip ++ [']']) = .acceptIfIp ip) (hok : ipOk ip = true) :
    mailbox litOk (l ++ '@' :: '[' :: ip ++ [']']) = true := by
  rw [lit_mailbox l ip hl hip, litVerdict] at h
  split at h
  · rename_i hc
    simp only [Bool.and_eq_true] at hc
    have hd : ('[' :: ip ++ [']']).all (· != '@') = true := by simp_all
    have e2 : l ++ '@' :: '[' :: ip ++ [']'] = l ++ '@' :: ('[' :: ip ++ [']']) := by simp
    rw [mailbox, e2, atSplits_one l _ (localChar_noAt l hl) hd]
    have hdom : domain ('[' :: ip ++ [']']) = false := by
      simp [domain, splitOn]
      split <;> simp [subDomain, letDig, isAlpha, isDigit]
    simp [localPart, hc.1.1.1.1.1.1, hdom, addressLiteral, List.getLast?_concat, hip_lit ip hok]
  · cases h

/-! ## Theorem 2: quoted local part -/

/-- Inside the opening quote, having read `acc`, with `bs` backslashes just before. -/
def Q (acc : List Char) (bs : Nat) : St :=
  { mode := .quote, orig := true, prev := some (acc.getLast?.getD '"'), bs := bs, qt := acc }

/-- Just after the closing quote of `"acc"`. -/
def QC (acc : List Char) : St :=
  { orig := true, prev := some '"', qt := acc, lpq := true, aq := true }

theorem step_open : step {} '"' = Q [] 0 := by
  simp [step, Q, stepAddr, isAtext, isAlpha, isDigit, atextSpecials]

theorem stepQ (acc : List Char) (bs : Nat) (c : Char) (h1 : c ≠ '"') (h2 : 32 ≤ c.toNat)
    (h3 : c.toNat < 127) :
    step (Q acc bs) c = Q (acc ++ [c]) (if c == '\\' then bs + 1 else 0) := by
  have : ¬ 128 ≤ c.toNat := by omega
  have h4 : ¬ c.toNat < 32 := by omega
  have h5 : c.toNat ≠ 127 := by omega
  simp [step, Q, stepQuote, h1, this, h4, h5, List.getLast?_concat]

theorem stepQ_esc (acc : List Char) (bs : Nat) (h : bs % 2 = 1) :
    step (Q acc bs) '"' = Q (acc ++ ['"']) 0 := by
  simp [step, Q, stepQuote, h, List.getLast?_concat]

theorem stepQ_close (acc : List Char) (k : Nat) : step (Q acc (2 * k)) '"' = QC acc := by
  simp [step, Q, QC, stepQuote]

/-- Reading RFC 5321 `*QcontentSMTP` never closes the quote early: the
    parser's backslash count stays even between quoted-pairs. -/
theorem runQ (body : List Char) (h : qcontent body = true) :
    ∀ acc k, ∃ k', runFrom (Q acc (2 * k)) body = Q (acc ++ body) (2 * k') := by
  induction body using qcontent.induct with
  | case1 => intro acc k; exact ⟨k, by simp [runFrom]⟩
  | case2 c r ih =>
    intro acc k
    simp only [qcontent, Bool.and_eq_true, decide_eq_true_eq] at h
    obtain ⟨⟨hc1, hc2⟩, hr⟩ := h
    have s1 : step (Q acc (2 * k)) '\\' = Q (acc ++ ['\\']) (2 * k + 1) := by
      rw [stepQ acc _ '\\' (by decide) (by decide) (by decide)]; rfl
    by_cases hq : c = '"'
    · subst hq
      obtain ⟨k', e⟩ := ih hr (acc ++ ['\\', '"']) 0
      refine ⟨k', ?_⟩
      simp only [runFrom, List.foldl_cons] at e ⊢
      rw [s1, stepQ_esc _ _ (by omega)]
      simpa using e
    · by_cases hb : c = '\\'
      · subst hb
        obtain ⟨k', e⟩ := ih hr (acc ++ ['\\', '\\']) (k + 1)
        refine ⟨k', ?_⟩
        simp only [runFrom, List.foldl_cons] at e ⊢
        rw [s1, stepQ _ _ '\\' (by decide) (by decide) (by decide)]
        simp only [beq_self_eq_true, ite_true] at e ⊢
        have : 2 * k + 1 + 1 = 2 * (k + 1) := by omega
        rw [this]; simpa using e
      · obtain ⟨k', e⟩ := ih hr (acc ++ ['\\', c]) 0
        refine ⟨k', ?_⟩
        simp only [runFrom, List.foldl_cons] at e ⊢
        have hc3 : c.toNat < 127 := by
          rcases Nat.lt_or_ge c.toNat 127 with h | h
          · exact h
          · omega
        rw [s1, stepQ _ _ c hq hc1 hc3]
        have : (c == '\\') = false := by simp [hb]
        rw [this]; simpa using e
  | case3 c r hne ih =>
    intro acc k
    have h' : (qtextSMTP c && qcontent r) = true := by
      by_cases hc : c = '\\'
      · cases r with
        | nil => subst hc; simp [qcontent, qtextSMTP] at h
        | cons x t => exact (hne x t hc rfl).elim
      · cases r with
        | nil => simpa [qcontent] using h
        | cons x t => rw [qcontent.eq_3 c (x :: t) (fun c' r' h1 _ => hc h1)] at h; exact h
    simp only [Bool.and_eq_true] at h'
    obtain ⟨hc, hr⟩ := h'
    have hq : c ≠ '"' := by rintro rfl; simp [qtextSMTP] at hc
    have hb : c ≠ '\\' := by rintro rfl; simp [qtextSMTP] at hc
    simp only [qtextSMTP, Bool.or_eq_true, Bool.and_eq_true, decide_eq_true_eq] at hc
    obtain ⟨k', e⟩ := ih hr (acc ++ [c]) 0
    refine ⟨k', ?_⟩
    simp only [runFrom, List.foldl_cons] at e ⊢
    rw [stepQ _ _ c hq (by omega) (by omega)]
    have : (c == '\\') = false := by simp [hb]
    rw [this]; simpa using e

theorem stepQC_at (q : List Char) : step (QC q) '@' = D q true false [] := by
  cases q with
  | nil => simp [step, QC, D, stepAddr, stepAt, isAtext, isAlpha, isDigit, atextSpecials]
  | cons a t => simp [step, QC, D, stepAddr, stepAt, flushQt, isAtext, isAlpha, isDigit, atextSpecials]

/-- The byte test in validateLocalPart's loop is qtextSMTP. -/
theorem qt_nat (n : Nat) :
    (!(decide (n ≤ 31) || n == 34 || n == 92 || decide (127 ≤ n))) =
    ((decide (32 ≤ n) && decide (n ≤ 33)) || (decide (35 ≤ n) && decide (n ≤ 91)) ||
      (decide (93 ≤ n) && decide (n ≤ 126))) := by
  by_cases h : n < 127
  · have : ∀ m, m < 127 → (!(decide (m ≤ 31) || m == 34 || m == 92 || decide (127 ≤ m))) =
        ((decide (32 ≤ m) && decide (m ≤ 33)) || (decide (35 ≤ m) && decide (m ≤ 91)) ||
          (decide (93 ≤ m) && decide (m ≤ 126))) := by decide
    exact this n h
  · have h' : 127 ≤ n := by omega
    have a : ¬ n ≤ 33 := by omega
    have b : ¬ n ≤ 91 := by omega
    have c : ¬ n ≤ 126 := by omega
    simp [h', a, b, c]

theorem quotedContentOk_eq (q : List Char) : quotedContentOk q = qcontent q := by
  induction q using quotedContentOk.induct with
  | case1 => rfl
  | case2 => rfl
  | case3 c r ih => simp [quotedContentOk, qcontent, ih]
  | case4 c r h1 h2 ih =>
    rw [quotedContentOk]
    · unfold qcontent; split
      · rename_i heq; simp at heq
      · rename_i c' r' heq
        simp only [List.cons.injEq] at heq
        obtain ⟨rfl, rfl⟩ := heq
        exact (h2 c' r' rfl rfl).elim
      · rename_i c' r' _ heq
        simp only [List.cons.injEq] at heq
        obtain ⟨rfl, rfl⟩ := heq
        rw [ih]; congr 1
        exact qt_nat c.toNat
    · exact h1
    · exact h2

/-- What the parser decides for `"q" "@" d` when `q` is RFC 5321
    `*QcontentSMTP`: refused if empty (rejectEmptyQuotedLocalPart), else the
    domain checks of Theorem 1 with the local part's wire length `|q| + 2`. -/
def quotedVerdict (q d : List Char) : Verdict :=
  if !q.isEmpty && decide (q.length + 2 ≤ 64) then
    if dottedQuad d then (if q.length + d.length + 5 ≤ 254 then .acceptIfIp d else .reject)
    else if domain d && fqdnOk d && labelsOk d && decide (q.length + d.length + 3 ≤ 254) then .accept
    else .reject
  else .reject

theorem finishQ (q d : List Char) (hq : qcontent q = true) (hne : q ≠ []) (hd : noDD d = true) :
    finish (D q true false d) = quotedVerdict q d := by
  have hloc : localOk q true = true := by simp [localOk, quotedContentOk_eq, hq, hne]
  have hle : ¬ q.isEmpty = true := by simpa using hne
  unfold quotedVerdict
  cases hdq : dottedQuad d with
  | true =>
    obtain ⟨-, hdn, hd0, -⟩ := dottedQuad_facts d hdq
    have hde : ¬ d.isEmpty = true := by simpa using hdn
    simp [finish, D, hdq, hle, hde, hd0, hloc]
    all_goals (repeat' split) <;> first | rfl | omega
  | false =>
    simp only [Bool.false_eq_true, ite_false]
    cases hdom : domain d with
    | true =>
      obtain ⟨-, hdn, hlast⟩ := domain_dots d hdom
      have hde : ¬ d.isEmpty = true := by simpa using hdn
      simp [finish, D, hdq, hle, hde, hlast, hloc, validDomainName_eq, hdom]
      cases fqdnOk d <;> cases labelsOk d <;> simp
      all_goals (repeat' split) <;> first | rfl | omega
    | false =>
      simp only [Bool.false_and, Bool.false_eq_true, ite_false, ite_self]
      simp only [finish, D, hdq, validDomainName_eq, hdom]
      by_cases hde : d = []
      · subst hde; simp
      · have : ¬ d.isEmpty = true := by simpa using hde
        simp [this, hdom]

/-- **Theorem 2.** For every RFC 5321 quoted local part `"q"` and domain `d`
    over atext and `.`, of any length, the parser's verdict is `quotedVerdict`:
    every such address within the limits is accepted, escaped quotes and
    backslashes included. -/
theorem quoted_mailbox (q d : List Char) (hq : qcontent q = true) (hd : d.all localChar = true) :
    model ('"' :: q ++ '"' :: '@' :: d) = quotedVerdict q d := by
  have e : '"' :: q ++ '"' :: '@' :: d = ['"'] ++ q ++ ['"'] ++ ['@'] ++ d := by simp
  rw [model, run_eq, e, runFrom_append, runFrom_append, runFrom_append, runFrom_append]
  have h0 : runFrom {} ['"'] = Q [] 0 := step_open
  rw [h0]
  obtain ⟨k', h1⟩ := runQ q hq [] 0
  rw [h1]
  have h2 : runFrom (Q ([] ++ q) (2 * k')) ['"'] = QC q := by
    simp only [List.nil_append]; exact stepQ_close q k'
  rw [h2]
  have h3 : runFrom (QC q) ['@'] = D q true false [] := stepQC_at q
  rw [h3]
  by_cases hne : q = []
  · subst hne
    have hv : quotedVerdict [] d = .reject := by simp [quotedVerdict]
    rw [hv]
    rcases runD_empty true false d [] hd with h | h
    · exact finish_rej _ h
    · rw [h]; simp [finish, D, localOk]
      all_goals (repeat' split) <;> simp
  · rcases runD q true false d [] hd rfl hne with ⟨hdd, h⟩ | ⟨hdd, h⟩
    · simp only [List.nil_append] at hdd h; rw [h]; exact finishQ q d hq hne hdd
    · rw [finish_rej _ h]
      simp only [List.nil_append] at hdd
      have hdq : dottedQuad d = false := by
        cases hdq : dottedQuad d
        · rfl
        · rw [(dottedQuad_facts d hdq).1] at hdd; exact absurd hdd (by simp)
      have hdom : domain d = false := by
        cases hdom : domain d
        · rfl
        · rw [(domain_dots d hdom).1] at hdd; exact absurd hdd (by simp)
      simp [quotedVerdict, hdq, hdom]

/-- The local part in Theorem 2 is an RFC 5321 Quoted-string. -/
theorem quotedString_of_qcontent (q : List Char) :
    quotedString ('"' :: q ++ ['"']) = qcontent q := by
  simp [quotedString, List.getLast?_concat]

end Mailbox

#print axioms Mailbox.dot_mailbox
#print axioms Mailbox.dot_accept_iff
#print axioms Mailbox.dot_ip
#print axioms Mailbox.dot_sound
#print axioms Mailbox.quoted_mailbox
#print axioms Mailbox.quotedString_of_qcontent
#print axioms Mailbox.lit_mailbox
#print axioms Mailbox.lit_sound
#print axioms Mailbox.mixed_words_accepted
#print axioms Mailbox.stray_angle_accepted
#print axioms Mailbox.not_sound
#print axioms Mailbox.leading_slash_rejected
#print axioms Mailbox.empty_quoted_rejected
#print axioms Mailbox.dotted_quad_to_ip

/-! ## Golden file for the PHP drift test

`lean --run ParserModel.lean ParserModel.golden` (from formal/lean/; writes the
file, so the `#print axioms` output above stays on stdout). The header lists the input
families; each family is every concatenation that picks one string from each
of its lists, in order. tests/LeanModelDriftTest.php reads the families from
the header, enumerates the same inputs, and checks the real parser against
every line: inputs not listed must be rejected. -/

namespace Mailbox.Golden
open Mailbox

def hex (n : Nat) : Char := if n < 10 then Char.ofNat (48 + n) else Char.ofNat (87 + n)

def jsonChar (c : Char) : String :=
  if c == '"' then "\\\"" else if c == '\\' then "\\\\"
  else if c.toNat < 32 || c.toNat == 127 then
    "\\u00" ++ String.ofList [hex (c.toNat / 16), hex (c.toNat % 16)]
  else c.toString

def json (s : String) : String := "\"" ++ String.join (s.toList.map jsonChar) ++ "\""
def jsonList (l : List String) : String := "[" ++ ",".intercalate (l.map json) ++ "]"

/-- Bytes outside atext that reach different branches, plus `a` and `-`. -/
def alpha : List String := ["a", "-", ".", "@", "\"", "\\", "[", "]", ">", "/", ";", "!"]
def upTo (n : Nat) (l : List String) : List (List (List String)) :=
  (List.range (n + 1)).map fun k => List.replicate k l
def tails : List String :=
  ["a.a", "a-a.a", "-a.a", "a!.a", "a", "a.a.", "a..a", "a.a>", "a.a>>", "a.a>a",
   "[1.1.1.1]", "[1.1.1.1]>", "[IPv6:2606:4700::1]", "[]", "[0]", "[a]b",
   "1.2.3.4", "10.0.0.1", "1.2.3.4.5"]
def qalpha : List String := ["a", " ", "\"", "\\", ".", ";", "\t", "\x01", "\x7f"]
def words : List String := ["a", "\"a\"", "\"\"", "\"a b\"", "a/", "\"a\\\"\""]

def families : List (List (List String)) :=
  (upTo 5 alpha).filter (· ≠ []) ++
  (upTo 3 alpha).map (· ++ [["@"], tails]) ++
  (upTo 4 qalpha).map (fun m => [["\""]] ++ m ++ [["\"@a.a"]]) ++
  [[words, ["."], words, ["@a.a", "@a.a>"]]]

def expand : List (List String) → List String
  | [] => [""]
  | l :: ls => l.flatMap fun x => (expand ls).map (x ++ ·)

def line (w : String) : Option String :=
  match model w.toList with
  | .accept => some ("A\t" ++ json w)
  | .acceptIfIp ip => some ("I\t" ++ json w ++ "\t" ++ json (String.ofList ip))
  | .outOfScope => some ("O\t" ++ json w)
  | .reject => none

end Mailbox.Golden

open Mailbox.Golden in
def main (args : List String) : IO Unit := do
  let h ← IO.FS.Handle.mk (args.headD "ParserModel.golden") .write
  h.putStrLn "# Verdicts of formal/lean/ParserModel.lean for tests/LeanModelDriftTest.php. Generated: do not edit."
  let mut total := 0
  for f in families do
    h.putStrLn ("family\t[" ++ ",".intercalate (f.map jsonList) ++ "]")
    total := total + (f.map List.length).foldl (· * ·) 1
  h.putStrLn ("total\t" ++ toString total)
  for f in families do
    for w in expand f do
      if let some l := line w then h.putStrLn l
