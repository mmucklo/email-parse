"""Write dfa.h: the token grammars of ../z3/grammar.py as C tables."""
import sys
sys.path.insert(0, '../z3')
from grammar import dfa, may, must

T = 'a.@QECS<>L'
row = lambda xs: '{' + ','.join(str(int(x)) for x in xs) + '}'
with open('dfa.h', 'w') as f:
    for name, g in (('may', may), ('must', must)):
        d, final, n = dfa(g)
        live = set(final)
        while more := {i for i in range(n) if i not in live and any(d[i, c] in live for c in T)}:
            live |= more
        f.write(f'static const unsigned char {name}_d[{n}][10]={{' + ','.join(row(d[i, c] for c in T) for i in range(n)) + '};\n')
        f.write(f'static const unsigned char {name}_f[{n}]={row(i in final for i in range(n))};\n')
        f.write(f'static const unsigned char {name}_x[{n}]={row(i not in live for i in range(n))};\n')
