"""RFC 5322 mailbox over the tokens of model.py, compiled to DFAs.

must: §3.2-3.4 without the obs- forms; the parser has to accept these.
may:  adds §4.4 obs-local-part, CFWS around dots, and phrase words that touch;
      also anything after whitespace following the address, which parseSingle()
      ignores. The parser must accept nothing else.
"""
class N:
    def __init__(s): s.e=[];s.t=[]
def lit(cs):
    a,b=N(),N(); a.t=[(c,b) for c in cs]; return a,b
def cat(*x):
    x=[f() for f in x]
    for (a,b),(c,d) in zip(x,x[1:]): b.e.append(c)
    return x[0][0],x[-1][1]
def alt(*x):
    a,b=N(),N()
    for f in x: p,q=f(); a.e.append(p); q.e.append(b)
    return a,b
def star(f):
    a,b=N(),N(); p,q=f(); a.e+=[p,b]; q.e+=[p,b]; return a,b
l=lambda cs:lambda:lit(cs); c=lambda *x:lambda:cat(*x); o=lambda *x:lambda:alt(*x); s=lambda f:lambda:star(f)
eps=lambda:(lambda n:(n,n))(N()); plus=lambda f:c(f,s(f)); opt=lambda f:o(f,eps)
W=s(l('SC')); W1=plus(l('SC')); A=plus(l('a')); Q=l('QE'); dot=l('.')
dots=c(A,s(c(dot,A)))
def mbox(addr,phrase): return o(addr,c(o(phrase,W),l('<'),addr,l('>'),W))
must=mbox(c(W,o(dots,Q),W,l('@'),W,o(dots,l('L')),W), c(W,o(A,Q),s(c(W1,o(A,Q))),W))
word=c(W,o(A,Q),W); da=c(W,A,W)
may=c(mbox(c(word,s(c(dot,word)),l('@'),o(c(da,s(c(dot,da))),c(W,l('L'),W))),plus(word)),opt(c(l('S'),s(l('a.@QECS<>L')))))
def dfa(f):
    a,b=f()
    def cl(ns):
        st=list(ns);seen=set(ns)
        while st:
            for m in st.pop().e:
                if m not in seen: seen.add(m);st.append(m)
        return frozenset(seen)
    q0=cl([a]);ids={q0:0};work=[q0];d={};F=set()
    while work:
        q=work.pop(); 
        if b in q:F.add(ids[q])
        for ch in 'a.@QECS<>L':
            r=cl({m for n in q for (x,m) in n.t if x==ch})
            if r not in ids: ids[r]=len(ids);work.append(r)
            d[ids[q],ch]=ids[r]
    return d,F,len(ids)
