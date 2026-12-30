--------------------------- MODULE RectorOwnership ---------------------------
(***************************************************************************)
(* Soundness of ParseOptionsSetterToWithRector's ownership analysis.       *)
(*                                                                         *)
(* A program is   pre ; loop(body)   where the loop body runs twice (an     *)
(* empty body means no loop). Statements act on one tracked variable o:     *)
(*                                                                         *)
(*   New          o := new ParseOptions()            (fresh object)        *)
(*   Unknown      o := $parser->getOptions()         (externally shared)   *)
(*   PropInit     o is $this->prop (injected, externally shared)           *)
(*   Set(v)       o->setX(v)   in 3.x: mutates the object o points to      *)
(*   Esc(k)       a new holder takes o's current object, via escape kind k *)
(*   Br(a, b)     if (?) { a } else { b }                                   *)
(*                                                                         *)
(* The rule rewrites a Set it judges "owned" into  o := o->withX(v)  (a     *)
(* fresh copy). Safe(r) holds iff, for every program and every branch       *)
(* outcome, every holder (o, each escape, the external holder) observes the *)
(* same configuration in the original and in the rewritten run.             *)
(* Sets the rule leaves alone get a TODO and fail loudly on 4.0: safe.      *)
(***************************************************************************)
EXTENDS Naturals, Sequences, FiniteSets, TLC

CONSTANTS MaxPre, MaxBody

\* Escape kinds. The current rule only notices the first three.
Seen   == {"Arg", "AssignVar", "PropStore"}
Unseen == {"ArrayItem", "ClosureUse", "Yield", "ListDestructure", "TernaryArg"}
Kinds  == Seen \cup Unseen

Atoms   == {[op |-> "New"], [op |-> "Unknown"], [op |-> "Set"]}
           \cup {[op |-> "Esc", k |-> k] : k \in Kinds}
BrAtoms == {[op |-> "New"], [op |-> "Unknown"], [op |-> "Esc", k |-> "Arg"]}
Stmts   == Atoms \cup {[op |-> "Br", a |-> a, b |-> b] : a, b \in BrAtoms}

SeqUpTo(S, n) == UNION {[1..m -> S] : m \in 0..n}

Programs == {[prop |-> p, pre |-> pr, body |-> bd] :
               p \in BOOLEAN, pr \in SeqUpTo(Stmts, MaxPre), bd \in SeqUpTo(Stmts, MaxBody)}

\* Program text in source order; a statement's decision is keyed by position.
Text(P) == P.pre \o P.body
\* Execution order: positions of pre, then body twice.
ExecPos(P) == [i \in 1..Len(P.pre) |-> i] \o [i \in 1..Len(P.body) |-> Len(P.pre) + i]
              \o [i \in 1..Len(P.body) |-> Len(P.pre) + i]

(***************************************************************************)
(* Analyses: Owned(P) = set of text positions of Set statements rewritten. *)
(***************************************************************************)

\* Current rule: one pass in text order; last write wins across branches;
\* $this->prop is always owned; only Seen escapes disown; loops ignored.
CurStep(owned, s) ==
  CASE s.op = "New"     -> TRUE
    [] s.op = "Unknown" -> FALSE
    [] s.op = "Esc"     -> IF s.k \in Seen THEN FALSE ELSE owned
    [] OTHER            -> owned

CurOwnedAfter(owned, s) ==
  IF s.op = "Br" THEN CurStep(CurStep(owned, s.a), s.b) ELSE CurStep(owned, s)

RECURSIVE CurScan(_, _, _)
CurScan(T, i, owned) ==
  IF i > Len(T) THEN {}
  ELSE (IF T[i].op = "Set" /\ owned THEN {i} ELSE {})
       \cup CurScan(T, i + 1, CurOwnedAfter(owned, T[i]))

OwnedCurrent(P) == CurScan(Text(P), 1, P.prop)  \* prop receiver starts "owned"

\* Fixed rule: every escape kind disowns; branches meet (AND); a property
\* receiver is never owned; inside a loop, if the body contains any escape
\* or Unknown, nothing in the body is owned.
RECURSIVE FixStep(_, _)
FixStep(owned, s) ==
  CASE s.op = "New"     -> TRUE
    [] s.op = "Unknown" -> FALSE
    [] s.op = "Esc"     -> FALSE
    [] s.op = "Br"      -> FixStep(owned, s.a) /\ FixStep(owned, s.b)
    [] OTHER            -> owned

RECURSIVE Taints(_)
Taints(s) == s.op \in {"Unknown", "Esc"}
             \/ (s.op = "Br" /\ (Taints(s.a) \/ Taints(s.b)))

RECURSIVE FixScan(_, _, _, _)
FixScan(T, i, owned, floor) ==   \* floor = positions >= floor are in a tainted loop
  IF i > Len(T) THEN {}
  ELSE (IF T[i].op = "Set" /\ owned /\ i < floor THEN {i} ELSE {})
       \cup FixScan(T, i + 1, FixStep(owned, T[i]), floor)

OwnedFixed(P) ==
  LET tainted == \E i \in 1..Len(P.body) : Taints(P.body[i])
  IN FixScan(Text(P), 1, FALSE,
             IF tainted THEN Len(P.pre) + 1 ELSE Len(Text(P)) + 1)

(***************************************************************************)
(* Concrete semantics. Objects: 0 = external shared object, 1.. = fresh.   *)
(* A state is [o, heap, holders, next, ver]; Set writes ver as the value,  *)
(* so every Set is distinguishable.                                        *)
(***************************************************************************)
Init0(P) == [o |-> 0,  \* prop or uninitialized: the shared object
             heap |-> (0 :> 0),
             holders |-> << >>, next |-> 1, ver |-> 1]

Exec1(st, s, rewrite) ==
  CASE s.op = "New" ->
         [st EXCEPT !.o = st.next, !.heap = st.heap @@ (st.next :> 0), !.next = st.next + 1]
    [] s.op = "Unknown" -> [st EXCEPT !.o = 0]
    [] s.op = "Esc" -> [st EXCEPT !.holders = Append(st.holders, st.o)]
    [] s.op = "Set" /\ ~rewrite ->
         [st EXCEPT !.heap = [st.heap EXCEPT ![st.o] = st.ver], !.ver = st.ver + 1]
    [] s.op = "Set" /\ rewrite ->
         [st EXCEPT !.o = st.next, !.heap = st.heap @@ (st.next :> st.ver),
                    !.next = st.next + 1, !.ver = st.ver + 1]

\* Branch outcomes are an explicit choice vector, shared by both runs.
RECURSIVE Run(_, _, _, _, _)
Run(P, owned, choices, j, st) ==
  LET E == ExecPos(P) IN
  IF j > Len(E) THEN st
  ELSE LET pos == E[j]
           s   == Text(P)[pos]
           s1  == IF s.op = "Br" THEN (IF choices[j] THEN s.a ELSE s.b) ELSE s
       IN Run(P, owned, choices, j + 1, Exec1(st, s1, pos \in owned))

Observe(st) == << st.heap[st.o], [i \in 1..Len(st.holders) |-> st.heap[st.holders[i]]], st.heap[0] >>

Safe(P, owned) ==
  \A choices \in [1..Len(ExecPos(P)) -> BOOLEAN] :
     Observe(Run(P, {}, choices, 1, Init0(P))) = Observe(Run(P, owned, choices, 1, Init0(P)))

(***************************************************************************)
(* Model: pick any program; check it.                                       *)
(***************************************************************************)
VARIABLE prog
Init == prog \in Programs
Next == UNCHANGED prog

CurrentRuleSound == Safe(prog, OwnedCurrent(prog))
FixedRuleSound   == Safe(prog, OwnedFixed(prog))

\* Sanity: the fixed rule still rewrites the plain case (it is not vacuous).
FixedRuleUseful  == ~(prog.prop = FALSE /\ prog.body = << >>
                      /\ prog.pre = << [op |-> "New"], [op |-> "Set"] >>)
                    \/ OwnedFixed(prog) = {2}
=============================================================================
