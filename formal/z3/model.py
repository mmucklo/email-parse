"""Token-level model of Parse::parseSingle() under rfc5322(), one address.

Tokens: a atext, . @ < >, Q quoted-string, E empty quoted-string, C comment,
S space, L domain literal. Each function mirrors the Parse.php method named
beside it. The same definition runs on Python values or on Z3 terms.
"""
try:
    import z3
except ImportError:            # `search` and `golden` run without Z3
    z3 = None
TOK='a.@QECS<>L'; T={c:i for i,c in enumerate(TOK)}
START,LOCAL,DOMAIN,AFTER=range(4)
B=['trim','aQ','qt','lpQ','acq','cala','split','angle','had','nm','nmE','abq','ld','per','lad','cda','ip','lbad','dbad','inv','done','acc','pend','eq']
# aT/lp/dom: 0 empty, 1 ends non-dot, 2 ends dot. lbad/abad: leading or doubled dot in the buffer.
B+=['abad']; I=['sub','aT','lp','dom']
def If(c,a,b):
    if isinstance(c,bool): return a if c else b
    return z3.If(c,a,b)
def And(*x):
    if any(v is False for v in x): return False
    y=[v for v in x if v is not True]
    return z3.And(*y) if y else True
def Or(*x):
    if any(v is True for v in x): return True
    y=[v for v in x if v is not False]
    return z3.Or(*y) if y else False
def Not(x): return (not x) if isinstance(x,bool) else z3.Not(x)
class S(dict):
    def up(s,c,**k):
        n=S(s)
        for f,v in k.items(): n[f]=If(c,v,s[f])
        return n
def mrg(c,a,b): return S({k:(a[k] if a[k] is b[k] else If(c,a[k],b[k])) for k in a})
def init():
    s=S({b:False for b in B}); s.update(sub=START,aT=0,lp=0,dom=0,trim=True); return s
def flushname(s):                                   # handleQuote()
    j=And(s['aT']!=0,s['qt'])
    s=s.up(j,aQ=True,qt=False)
    s=s.up(True,abq=False,ld=False,lad=False)
    q=s['qt']; a=And(Not(q),s['aT']!=0)
    s2=s.up(q,nm=True,qt=False)
    return s2.up(a,nm=True,aQ=False,aT=0,abad=False,inv=Or(s['inv'],s['per']))
def finish(s):                                      # addAddress()
    dom=Or(s['ip'],And(s['dom']==1,Not(s['dbad'])))
    lquoted=s['lpQ']
    lok=If(lquoted,True,And(s['lp']==1,Not(s['lbad'])))
    name_ok=Or(s['had'],Not(Or(s['nm'],s['nmE'])))
    at=Or(s['sub']==DOMAIN,s['sub']==AFTER)
    ok=And(Not(s['inv']),at,dom,lok,name_ok,Not(s['angle']),s['aT']==0,Not(s['qt']))
    return s.up(True,done=True,acc=ok)
def ws(s,la):                                       # handleAddressWhitespace(); la = next non-space token, None at end
    c=(la==T['C']) if la is not None else False; at=(la==T['@']) if la is not None else False
    some=And(la is not None,Not(c))
    loc=s['sub']==LOCAL; dm=s['sub']==DOMAIN; af=s['sub']==AFTER; st=s['sub']==START
    ab1=And(some,loc,Or(at,And(s['angle'],s['lp']==0,s['aT']==0,Not(s['qt']),Not(s['lpQ']))))
    empt=And(dm,s['dom']==0,Not(s['ip']))
    ab2=And(some,Or(dm,af),empt)
    ab3=And(some,Or(dm,af),Not(empt),s['angle'])
    ab4=And(some,st,at,Or(s['aT']!=0,s['lpQ']))
    r1=s.up(ab3,sub=AFTER)
    r2=s.up(And(dm,Not(empt)),sub=AFTER)   # comment follows
    e=finish(s)                                     # ends the address
    r3=s.up(True,nmE=Or(s['nmE'],And(s['lpQ'],Not(s['qt']),s['aT']==0)))
    r3=flushname(r3); r3=r3.up(True,nm=Or(r3['nm'],False))
    r3=mrg(loc,s.up(True,inv=True),r3)
    r=mrg(Or(ab1,ab2,ab3,ab4),r1,mrg(c,r2,mrg(Or(dm,af),e,r3)))
    return r.up(True,acq=False,cala=False,cda=False)
def word(s,t):                                      # flags set by the token after a quote / comment
    w=Or(t==T['a'],t==T['Q'],t==T['E'])
    s=s.up(And(s['acq'],w),inv=True)
    s=s.up(And(s['cala'],w),split=True)
    s=s.up(And(s['cda'],t==T['a']),inv=True)
    return s.up(True,acq=False,cala=False,cda=False)
def tok(s,t):
    pre=And(s['trim'],Or(t==T['Q'],t==T['E'],t==T['C']))
    s=mrg(pre,s,word(s,t)); loc=s['sub']==LOCAL; dm=s['sub']==DOMAIN; af=s['sub']==AFTER; st=s['sub']==START
    R={}
    # C
    c=s.up(And(Or(loc,st),Or(s['aT']!=0,s['lp']!=0,s['lpQ'])),cala=True).up(And(dm,s['dom']==1),cda=True); R['C']=c
    # <
    o=flushname(s.up(True,sub=LOCAL,angle=True,had=True,lpQ=False,split=False)); R['<']=mrg(st,o,s.up(True,inv=True))
    # >
    good=And(s['angle'],Or(dm,And(af,Or(s['dom']!=0,s['ip']))))
    R['>']=mrg(good,s.up(True,sub=AFTER,angle=False),s.up(True,inv=True))
    # quotes
    p=If(loc,s['lp'],s['aT'])
    q=s.up(p==1,abq=True)
    q=q.up(True,lpQ=True,acq=True,lad=False)
    bad=s.up(True,inv=True)
    # the closing quote leaves quote_temp set (Q) or empty (E); a second quote is stopped by acq
    R['Q']=mrg(Or(dm,af),bad,q.up(True,qt=True)); R['E']=mrg(Or(dm,af),bad,q)
    # @
    hq=Or(s['qt'],s['aQ'],s['lpQ'])
    ainv=Or(dm,af,s['abq'],And(hq,s['ld']),And(hq,s['lad']),s['split'],
            And(s['angle'],s['lp']==0,Not(s['qt']),s['aT']==0,Not(s['lpQ'])))   # last: obs-route, never closed here
    a=s.up(And(s['aT']!=0,s['qt']),aT=1,aQ=True,qt=False)
    qq=a['qt']; aa=And(Not(qq),a['aT']!=0)
    b=a.up(qq,lp=1,qt=False,lpQ=True)
    b=b.up(aa,lp=a['aT'],lbad=a['abad'],aT=0,lpQ=a['aQ'],aQ=False,per=False,abad=False)
    R['@']=mrg(ainv,bad,b.up(True,sub=DOMAIN,lad=False))
    # L
    R['L']=mrg(And(dm,s['dom']==0,Not(s['ip'])),s.up(True,ip=True,sub=AFTER),bad)
    # .
    l=s.up(s['qt'],lp=1,qt=False,lpQ=True)
    linv=And(l['lp']==0,Not(l['lpQ']))
    l=mrg(linv,bad,l.up(True,lbad=Or(l['lbad'],l['lp']!=1),lp=2,lad=True))
    d=s.up(True,dbad=Or(s['dbad'],s['dom']!=1),dom=2)
    h=s.up(And(s['aT']==0,Not(s['qt'])),ld=True)
    h=h.up(s['qt'],aT=1,aQ=True,qt=False)
    h=h.up(True,abad=Or(h['abad'],h['aT']!=1),aT=2,per=True,lad=True)
    # '..' in the domain is rejected when the address is validated (dbad)
    R['.']=mrg(s['lad'],bad,mrg(loc,l,mrg(dm,d,mrg(af,bad,h))))
    # atext
    l=s.up(s['qt'],qt=False,lpQ=True).up(True,lp=1); d=s.up(True,dom=1)
    h=s.up(s['qt'],aQ=True,qt=False).up(True,aT=1)
    R['a']=mrg(loc,l,mrg(dm,d,h))
    # AFTER_DOMAIN takes the else branch and appends to address_temp
    r=R['a'].up(True,lad=False)
    for k in 'C.@QE<>L': r=mrg(t==T[k],R[k],r)
    return r.up(True,trim=False)
def step(s,t):
    sp=t==T['S']
    # resolve a pending whitespace run with t as lookahead
    r=mrg(s['pend'],ws(s,t).up(True,pend=False),s)
    r=mrg(Or(r['done'],r['inv']),r,tok(r,t))
    q=s.up(Not(s['trim']),pend=True)
    out=mrg(sp,q,r)
    return mrg(Or(s['done'],s['inv']),s,out)
def end(s):
    r=mrg(s['pend'],ws(s,None).up(True,pend=False),s)
    return mrg(s['done'],s,mrg(r['done'],r,finish(r)))['acc']
