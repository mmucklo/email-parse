"""usage: check.py search | bugs <maxLen> | prove <sound|complete> [seconds] | golden | cover

search  every reachable state of model x grammar, so any input length (no Z3)
bugs    Z3: list counterexamples up to maxLen tokens
prove   Z3 Spacer: decide the property for every length
golden  write mailbox.golden, replayed by tests/Z3ModelDriftTest.php (no Z3)
cover   print one input per reachable state and next token with its verdict (no Z3)
"""
import sys, time
from model import B, I, S, T, TOK, end, init, step, z3
from grammar import dfa, may, must

PROPS = {   # name: (grammar, violation(accepted, in grammar))
    'sound': (may, lambda a, g: a and not g, lambda a, g: z3.And(a, z3.Not(g))),
    'complete': (must, lambda a, g: g and not a, lambda a, g: z3.And(g, z3.Not(a))),
}
KEYS = B + I
key = lambda s: tuple(s[k] for k in KEYS)


def walk(grammars):
    """Yield (input, accepted, DFA states) for each reachable state and next token."""
    delta = [dfa(g)[0] for g in grammars]
    s0, q0, memo = init(), (0,) * len(delta), {}
    seen, front = {(key(s0), q0)}, [(s0, q0, '')]
    while front:
        nxt = []
        for s, q, w in front:
            for c in TOK:
                k = (key(s), c)
                if k not in memo:
                    r = step(s, T[c])
                    memo[k] = (r, end(r))
                r, acc = memo[k]
                p = tuple(d[x, c] for d, x in zip(delta, q))
                yield w + c, acc, p
                if (key(r), p) not in seen:
                    seen.add((key(r), p))
                    nxt.append((r, p, w + c))
        front = nxt
    print(len(seen), 'reachable states', file=sys.stderr)


def search():
    failed = False
    for name, (g, bad, _) in PROPS.items():
        final = dfa(g)[1]
        found = [w for w, acc, (q,) in walk([g]) if bad(acc, q in final)]
        print(name, 'holds for every length' if not found else f'FAILS: {found[:20]}')
        failed |= bool(found)
    return failed


def lift(s):
    return S({k: z3.BoolVal(v) if isinstance(v, bool) else z3.BitVecVal(v, 2) if isinstance(v, int) else v for k, v in s.items()})


def advance(d, q, t):
    e = q
    for (a, c), p in d.items():
        e = z3.If(z3.And(q == a, t == T[c]), z3.BitVecVal(p, 7), e)
    return e


def bugs(n):
    for name, (g, _, bad) in PROPS.items():
        d, final, _ = dfa(g)
        so, s, q, ts = z3.Solver(), lift(init()), z3.BitVecVal(0, 7), []
        for i in range(1, n + 1):
            t = z3.BitVec(f't{i}', 4)
            ts.append(t)
            r, e = lift(step(s, t)), advance(d, q, t)
            s = S({k: z3.FreshConst(r[k].sort(), k) for k in KEYS})
            q = z3.FreshConst(e.sort(), 'q')
            so.add(z3.ULT(t, 10), q == e, *[s[k] == r[k] for k in KEYS])
            so.push()
            so.add(bad(end(s), z3.Or([q == x for x in final])))
            out = []
            while so.check() == z3.sat:
                w = [so.model().eval(x, True).as_long() for x in ts]
                out.append(''.join(TOK[x] for x in w))
                so.add(z3.Or([x != y for x, y in zip(ts, w)]))
            so.pop()
            print(name, 'length', i, len(out), 'counterexamples', out[:10], flush=True)


def prove(name, seconds):
    g, _, bad = PROPS[name]
    d, final, _ = dfa(g)
    t, q = z3.BitVec('t', 4), z3.BitVec('q', 7)
    v = S({b: z3.Bool(b) for b in B} | {i: z3.BitVec(i, 2) for i in I})
    fp = z3.Fixedpoint()
    fp.set(engine='spacer', timeout=seconds * 1000)
    P = z3.Function('P', *[v[k].sort() for k in KEYS], q.sort(), z3.BoolSort())
    B_ = z3.Function('bad', z3.BoolSort())
    fp.register_relation(P, B_)
    fp.declare_var(t, q, *[v[k] for k in KEYS])
    s0, r, here = lift(init()), lift(step(v, t)), P(*[v[k] for k in KEYS], q)
    fp.rule(P(*[s0[k] for k in KEYS], z3.BitVecVal(0, 7)))
    fp.rule(P(*[r[k] for k in KEYS], advance(d, q, t)), [here, z3.ULT(t, 10)])
    fp.rule(B_(), [here, bad(end(v), z3.Or([q == x for x in final]))])
    t0 = time.time()
    try:
        res = str(fp.query(B_()))
    except z3.Z3Exception as e:
        res = f'unknown ({e})'
    print(name, {'unsat': 'proved for every length', 'sat': 'FAILS'}.get(res, res), f'{time.time() - t0:.0f}s')


def golden(n=5):
    acc, level = [], [('', init())]
    memo = {}
    for _ in range(n):
        nxt = []
        for w, s in level:
            for c in TOK:
                k = (key(s), c)
                if k not in memo:
                    r = step(s, T[c])
                    memo[k] = (r, end(r))
                r, a = memo[k]
                nxt.append((w + c, r))
                if a:
                    acc.append(w + c)
        level = nxt
    with open('mailbox.golden', 'w') as f:
        f.write(f'{TOK}\t{n}\n' + ''.join(w + '\n' for w in acc))
    print(len(acc), 'accepted')


if __name__ == '__main__':
    a = sys.argv[1:] or ['']
    if a[0] == 'search':
        sys.exit(search())
    elif a[0] == 'bugs' and len(a) == 2:
        bugs(int(a[1]))
    elif a[0] == 'prove' and len(a) > 1 and a[1] in PROPS:
        prove(a[1], int(a[2]) if len(a) > 2 else 3600)
    elif a[0] == 'golden':
        golden()
    elif a[0] == 'cover':
        for w, acc, _ in walk([may, must]):
            print(w, int(acc))
    else:
        sys.exit(__doc__)
