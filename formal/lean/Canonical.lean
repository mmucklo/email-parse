/-!
# `ParsedEmailAddress::canonical()` local-part quoting

Model of the quoted branch of `canonical()`:

    '"' . addcslashes($localPartParsed, '"\\') . '"'

against RFC 5322 §3.2.4 quoted-string (RFC 6532 §3.2 UTF-8 extension; FWS
restricted to a single WSP since `canonical()` never folds).

Results
* `roundtrip`   : for every local part `s` of any length whose characters are
                  representable in a quoted-string, decoding `quote s` yields `s`.
* `quote_inj`   : distinct local parts never render to the same quoted form.
* `needs_quotable` : the precondition is necessary (CR is not representable).
* `raw_breaks`  : through 3.9, canonical() passed the *raw* quoted content
                  (quoted-pairs still escaped) to `quote`, changing the mailbox.
* `fixed_sound` : quoting the *decoded* content (the 3.10 fix) is always sound.
-/

namespace Canonical

def isVchar (c : Char) : Bool := 0x21 ≤ c.toNat && c.toNat ≤ 0x7e
def isWsp (c : Char) : Bool := c == ' ' || c == '\t'
/-- RFC 6532 §3.2: UTF8-non-ascii extends VCHAR / qtext. -/
def isNonAscii (c : Char) : Bool := 0x80 ≤ c.toNat
/-- Characters a quoted-string can carry (raw or as a quoted-pair). -/
def quotable (c : Char) : Bool := isVchar c || isWsp c || isNonAscii c
/-- RFC 5322 §3.2.4 qtext (+ RFC 6532): printable, not DQUOTE, not backslash. -/
def isQtext (c : Char) : Bool := (isVchar c || isNonAscii c) && c != '"' && c != '\\'

/-- `addcslashes($s, '"\\')` -/
def escape : List Char → List Char
  | [] => []
  | c :: cs => (if c == '"' || c == '\\' then ['\\', c] else [c]) ++ escape cs

def quote (s : List Char) : List Char := '"' :: (escape s ++ ['"'])

/-- Recognizer/decoder for the body of a quoted-string after the opening DQUOTE:
    `*(qtext / WSP / quoted-pair) DQUOTE`, returning the decoded content. -/
def unescape : List Char → Option (List Char)
  | [] => none
  | [c] => if c == '"' then some [] else none
  | c :: tl@(d :: rest) =>
    if c == '"' then none
    else if c == '\\' then
      (if quotable d then (unescape rest).map (d :: ·) else none)
    else if isQtext c || isWsp c then (unescape tl).map (c :: ·)
    else none

def unquote : List Char → Option (List Char)
  | '"' :: rest => unescape rest
  | _ => none

theorem plain_ok (c : Char) (hq : quotable c = true)
    (h1 : (c == '"') = false) (h2 : (c == '\\') = false) :
    (isQtext c || isWsp c) = true := by
  unfold quotable at hq
  unfold isQtext
  cases hv : isVchar c <;> cases hw : isWsp c <;> cases hn : isNonAscii c <;>
    simp_all [bne]

theorem escape_ne_nil (cs : List Char) : escape cs ++ ['"'] ≠ [] := by simp

theorem body_roundtrip :
    ∀ s : List Char, (∀ c ∈ s, quotable c = true) → unescape (escape s ++ ['"']) = some s
  | [], _ => by simp [escape, unescape]
  | c :: cs, h => by
    have ih := body_roundtrip cs (fun x hx => h x (List.mem_cons_of_mem c hx))
    have hc := h c (List.mem_cons_self ..)
    by_cases hs : (c == '"' || c == '\\') = true
    · -- quoted-pair: '\\' :: c :: (escape cs ++ ['"'])
      have hcq : quotable c = true := hc
      simp only [escape, hs, ite_true, List.cons_append, List.nil_append]
      rw [unescape]
      simp [hcq, ih]
    · -- plain character
      have hs' : (c == '"' || c == '\\') = false := by simpa using hs
      have h1 : (c == '"') = false := by
        cases e : (c == '"') <;> simp_all
      have h2 : (c == '\\') = false := by
        cases e : (c == '\\') <;> simp_all
      simp only [escape, hs', Bool.false_eq_true, ite_false, List.cons_append, List.nil_append]
      cases ht : escape cs ++ ['"'] with
      | nil => exact absurd ht (escape_ne_nil cs)
      | cons d rest =>
        rw [ht] at ih
        rw [unescape]
        simp [h1, h2, plain_ok c hc h1 h2, ih]

/-- Unbounded round trip: decoding the quoted form returns the local part. -/
theorem roundtrip (s : List Char) (h : ∀ c ∈ s, quotable c = true) :
    unquote (quote s) = some s := by
  simp [quote, unquote, body_roundtrip s h]

/-- Injectivity: two different local parts never share a canonical quoted form. -/
theorem quote_inj (s t : List Char)
    (hs : ∀ c ∈ s, quotable c = true) (ht : ∀ c ∈ t, quotable c = true)
    (h : quote s = quote t) : s = t := by
  have e1 := roundtrip s hs
  have e2 := roundtrip t ht
  rw [h, e2] at e1
  exact (Option.some.inj e1).symm

/-- The precondition is necessary: a CR in the local part has no quoted-string form. -/
theorem needs_quotable : unquote (quote ['a', '\r', 'b']) = none := by
  simp [unquote, quote, escape, unescape, isQtext, isVchar, isWsp, isNonAscii]

/-- The parser stores quoted content with quoted-pairs still escaped:
    input `"a\"b"` yields `localPartParsed = a\"b` (raw) whose meaning is `a"b`.
    Through 3.9 canonical() quoted the raw string, so its output decoded to
    `a\"b`: a different mailbox. -/
theorem raw_breaks :
    let raw     := ['a', '\\', '"', 'b']
    let decoded := ['a', '"', 'b']
    unescape (raw ++ ['"']) = some decoded ∧ unquote (quote raw) ≠ some decoded := by
  simp [unquote, quote, escape, unescape, quotable, isQtext, isVchar, isWsp, isNonAscii]

/-- Nor was it idempotent on that input: each pass added escapes. -/
theorem raw_not_idempotent :
    quote ['a', '\\', '"', 'b'] ≠ quote ['a', '"', 'b'] := by decide

/-- Every decoded character is quotable (decoder output is representable). -/
theorem unescape_quotable :
    ∀ (l s : List Char), unescape l = some s → ∀ c ∈ s, quotable c = true
  | [], s, h => by simp [unescape] at h
  | [c], s, h => by
    unfold unescape at h
    split at h
    · cases h; intro x hx; simp at hx
    · cases h
  | c :: d :: rest, s, h => by
    unfold unescape at h
    split at h
    · cases h
    · split at h
      · split at h
        · rename_i hd
          cases hr : unescape rest with
          | none => simp [hr] at h
          | some s' =>
            simp [hr] at h
            subst h
            intro x hx
            cases hx with
            | head => exact hd
            | tail _ hx' => exact unescape_quotable rest s' hr x hx'
        · cases h
      · split at h
        · rename_i hq
          cases hr : unescape (d :: rest) with
          | none => simp [hr] at h
          | some s' =>
            simp [hr] at h
            subst h
            intro x hx
            cases hx with
            | head =>
              unfold quotable
              unfold isQtext at hq
              cases hv : isVchar c <;> cases hw : isWsp c <;> cases hn : isNonAscii c <;>
                simp_all
            | tail _ hx' => exact unescape_quotable (d :: rest) s' hr x hx'
        · cases h

/-- The fix: decode the stored quoted content, then quote it. Sound for every
    syntactically valid quoted-string body, of any length. -/
theorem fixed_sound (raw s : List Char) (h : unescape (raw ++ ['"']) = some s) :
    unquote (quote s) = some s :=
  roundtrip s (unescape_quotable _ _ h)

#print axioms roundtrip
#print axioms quote_inj
#print axioms needs_quotable
#print axioms raw_breaks
#print axioms raw_not_idempotent
#print axioms fixed_sound

end Canonical
