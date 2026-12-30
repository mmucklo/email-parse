/* Byte-level C port of Parse::parseSingle() under rfc5322(), for ASCII input
   without NUL or '[':
   verdict and simple_address. Function names follow src/Parse.php. */
#include <string.h>
#include "dfa.h"
#define M 24
typedef struct { char b[M]; int n; } B;
static void ap(B*x,char c){ x->b[x->n++]=c; } static void app(B*x,B*y){ for(int i=0;i<y->n;i++) ap(x,y->b[i]); y->n=0; }
enum{START,LOCAL,DOMAIN,AFTER}; enum{TRIM,ADDR,QUOTE,COMMENT,ROUTE};
typedef struct { int st,sub,inv,nest,abq,ld,mixed,lad,cda,acq,cala,split,angle,had,tq,nc,aQ,lpQ,per,special,cesc,nm,done; B a,q,lp,dom,rt; } X;
static int atext(char c){ return (c>='a'&c<='z')|(c>='A'&c<='Z')|(c>='0'&c<='9')|c=='_'|c=='-'|c=='!'|c=='#'|c=='$'|c=='%'|c=='&'|c=='\''|c=='*'|c=='+'|c=='/'|c=='='|c=='?'|c=='^'|c=='`'|c=='{'|c=='|'|c=='}'|c=='~'; }
static int ldh(char c){ return ((c>='a')&(c<='z'))|((c>='A')&(c<='Z'))|((c>='0')&(c<='9'))|(c=='-'); }
static int ws(char c){ return (c==' ')|(c=='\t'); }
static int ctl(char c){ return (c!='\t')&((c<32)|(c==127)); }
static void handleQuote(X*x){
  if(x->a.n||x->q.n||x->lpQ||x->aQ) x->nm=1;
  if(x->per>0) x->inv=1;
  x->abq=x->ld=x->mixed=x->lad=x->aQ=x->lpQ=x->tq=0; x->a.n=x->q.n=0; }
static int handleWs(X*x,const char*s,int n,int i){
  int fc=0; char la=0; for(int j=i+1;j<n;j++){ char c=s[j]; if(c=='('){fc=1;break;} if(c!=' '&&c!='\t'&&c!='\r'&&c!='\n'){la=c;break;} }
  if(!fc&&la){
    if(x->sub==LOCAL){ if(la=='@') return 0; if(x->angle&&!x->lp.n&&!x->a.n&&!x->q.n&&!x->lpQ) return 0; }
    else if(x->sub==DOMAIN||x->sub==AFTER){ if(x->sub==DOMAIN&&!x->dom.n) return 0; if(x->angle){ x->sub=AFTER; return 0; } }
    else if(la=='@'&&(x->a.n||x->lpQ)) return 0; }
  if(fc){ if(x->sub==DOMAIN&&x->dom.n) x->sub=AFTER; return 0; }
  if(x->sub==DOMAIN||x->sub==AFTER){ for(int k=i;k<n&&(ws(s[k])||s[k]=='\r'||s[k]=='\n');k++) if(!ws(s[k])){ x->inv=1; break; } x->done=1; return 1; }
  if(x->sub==LOCAL) x->inv=1; else handleQuote(x);
  return 0; }
static void handleAt(X*x){
  int hq=x->q.n||x->aQ||x->lpQ;
  if(x->sub==DOMAIN||x->sub==AFTER||x->tq||(!hq&&x->a.n&&((x->a.b[0]=='/')|(x->a.b[0]=='|')))||x->special||x->abq||(hq&&x->ld)||(hq&&x->lad)||x->split){ x->inv=1; return; }
  if(x->angle&&!x->rt.n&&!x->lp.n&&!x->q.n&&!x->a.n&&!x->lpQ){ x->st=ROUTE; ap(&x->rt,'@'); return; }
  x->sub=DOMAIN; x->lad=0;
  if(x->a.n&&x->q.n){ app(&x->a,&x->q); x->aQ=1; }
  if(x->q.n){ app(&x->lp,&x->q); x->lpQ=1; }
  else if(x->a.n){ x->lp.n=0; app(&x->lp,&x->a); x->lpQ=hq; x->aQ=0; x->per=0; } }
static void addr(X*x,const char*s,int n,int i){
  char c=s[i],p=i?s[i-1]:0;
  if(x->acq){ x->acq=0; if(c=='"'||atext(c)){ if(x->sub==START) x->tq=1; else x->inv=1; } }
  if(x->cala){ x->cala=0; if(c=='"'||atext(c)) x->split=1; }
  if(x->cda){ x->cda=0; if(atext(c)) x->inv=1; }
  if(atext(c)) goto at;
  if(c=='('){ x->st=COMMENT; x->nest=1; return; }
  if(c==','){ x->inv=1; return; }
  if(ws(c)){ handleWs(x,s,n,i); return; }
  if(c=='<'){ if(x->sub!=START){ x->inv=1; return; } x->sub=LOCAL; x->special=0; x->angle=x->had=1; x->split=0; handleQuote(x); if(x->nc) x->inv=1; return; }
  if(c=='>'){ if(!x->angle) x->inv=1; else if(x->sub==DOMAIN||(x->sub==AFTER&&x->dom.n)){ x->sub=AFTER; x->angle=0; } else x->inv=1; return; }
  if(c=='"'){ if(x->sub==DOMAIN||x->sub==AFTER){ x->inv=1; return; } B*b=x->sub==LOCAL?&x->lp:&x->a; if(b->n){ if(b->b[b->n-1]!='.') x->abq=1; else x->mixed=1; } x->lad=0; x->st=QUOTE; return; }
  if(c=='@'){ handleAt(x); return; }
  if(c=='.'){
    if(p=='.'||x->lad){ x->inv=1; return; }
    if(x->sub==LOCAL){ if(x->q.n){ app(&x->lp,&x->q); x->lpQ=1; } if(!x->lp.n&&!x->lpQ) x->inv=1; else { ap(&x->lp,c); x->lad=1; } }
    else if(x->sub==DOMAIN) ap(&x->dom,c); else if(x->sub==AFTER) x->inv=1;
    else { if(!x->a.n&&!x->lpQ) x->ld=1; if(x->q.n){ app(&x->a,&x->q); x->aQ=1; } ap(&x->a,c); x->lad=1; x->per++; }
    return; }
  if(0){ at: x->lad=0;
    if(((c=='/')|(c=='|'))&&!x->lp.n&&!x->a.n&&!x->lpQ&&(x->sub==LOCAL||(x->sub==START&&!x->nm))){ x->inv=1; return; }
    if(x->sub==LOCAL){ if(x->q.n){ app(&x->lp,&x->q); x->lpQ=1; } ap(&x->lp,c); }
    else if(x->sub==DOMAIN) ap(&x->dom,c);
    else { if(x->q.n){ app(&x->a,&x->q); x->aQ=1; } ap(&x->a,c); }
    return; }
  x->lad=0;
  if(x->sub==START){ if(x->q.n){ app(&x->a,&x->q); x->aQ=1; } x->special=1; if(ctl(c)) x->nc=1; ap(&x->a,c); } else x->inv=1; }
/* OBS_DOMAIN_LIST; no folding in single mode, so CR and LF never match */
static int rws(B*r,int i){ for(;;){ if(i<r->n&&ws(r->b[i])) i++; else if(i<r->n&&r->b[i]=='('){ int j=i,z=0; do{ if(j>=r->n) return i; char c=r->b[j++]; if(c=='\\'){ if(j>=r->n) return i; c=r->b[j++]; } else if(c=='(') z++; else if(c==')') z--; if(ctl(c)) return i; }while(z); i=j; } else return i; } }
static int ratom(B*r,int i){ int j=i; while(j<r->n&&atext(r->b[j])) j++; return j==i?-1:j; }
static int rdom(B*r,int i){ i=ratom(r,rws(r,i)); while(i>=0){ int j=rws(r,i); if(j<r->n&&r->b[j]=='.') i=ratom(r,rws(r,j+1)); else return j; } return -1; }
static int route(B*r){ int i=rdom(r,1); while(i>=0&&i<r->n){ if(r->b[i]!=',') return 0; i=rws(r,i+1); if(i<r->n&&r->b[i]=='@') i=rdom(r,i+1); } return i>=0; }
/* returns 1 and the address in out when accepted */
int parse(const char*s,int n,B*out){
  X x; memset(&x,0,sizeof x); x.st=TRIM; int i;
  for(i=0;i<n&&!x.inv&&!x.done;i++){ char c=s[i];
    if(x.st==TRIM){ if(ws(c)) continue; x.st=ADDR; if(c=='"'){x.st=QUOTE;continue;} if(c=='('){x.st=COMMENT;x.nest=1;continue;} }
    if(x.st==ADDR) addr(&x,s,n,i);
    else if(x.st==ROUTE){ int in=x.nest>0; if(x.cesc) x.cesc=0; else if(c=='\\'&&in) x.cesc=1; else if(c=='(') x.nest++; else if(c==')'&&in) x.nest--;
      if(in) ap(&x.rt,c); else if(c==':'){ x.st=ADDR; x.sub=LOCAL; if(!route(&x.rt)) x.inv=1; } else if(c=='>') x.inv=1; else ap(&x.rt,c); }
    else if(x.st==QUOTE){ if(c=='"'){ int k=0; for(int j=i-1;j>=0&&s[j]=='\\';j--) k++; if(k&1) ap(&x.q,c); else { x.st=ADDR; x.lpQ=1; x.acq=1; } } else if(ctl(c)) x.inv=1; else ap(&x.q,c); }
    else { if(ctl(c)) x.inv=1; else if(x.cesc) x.cesc=0; else if(c=='\\') x.cesc=1; else if(c==')'){ if(--x.nest<=0){ x.st=ADDR; if((x.sub==LOCAL||x.sub==START)&&(x.a.n||x.lp.n||x.lpQ)) x.cala=!x.lad; else if(x.sub==DOMAIN&&x.dom.n&&x.dom.b[x.dom.n-1]!='.') x.cda=1; } } else if(c=='(') x.nest++; } }
  if(x.inv||x.st!=ADDR||x.a.n||x.q.n||(!x.lp.n&&!x.lpQ)||!x.dom.n||x.angle) return 0;
  if(!x.had&&x.nm) return 0;
  int st=1; for(i=0;i<x.dom.n;i++){ char c=x.dom.b[i]; if(c=='.'){ if(st||x.dom.b[i-1]=='-') return 0; st=1; } else { if(!ldh(c)||(st&&c=='-')) return 0; st=0; } }
  if(st||x.dom.b[x.dom.n-1]=='-') return 0;
  if(!x.lpQ){ st=1; for(i=0;i<x.lp.n;i++){ char c=x.lp.b[i]; if(c=='.'){ if(st) return 0; st=1; } else { if(!atext(c)) return 0; st=0; } } if(st) return 0; }
  out->n=0; if(x.lpQ) ap(out,'"'); app(out,&x.lp); if(x.lpQ) ap(out,'"'); ap(out,'@'); app(out,&x.dom); return 1; }
/* RFC reference: forward lexer, then the token DFAs of formal/z3/grammar.py.
   bit0 in `may`, bit1 in `must`; out = address text. 4 = has an obs-route, 8 = and it is an obs-domain-list. */
int ref(const char*s,int n,B*out,int rejected){
  int i=0,dy=0,du=0,at=0,lt=0,dend=0,odd=0,r=0,q=0; out->n=0; B l,d; l.n=d.n=0; int lq=0,words=0;
  while(i<n){ char c=s[i]; int t; int b=i;
    if(dend&&!ws(c)&&c!='('){ if(may_f[dy]) r|=1; goto text; }   /* parseSingle() ignores text after whitespace */
    if(c==',') return r&12;
    if(atext(c)){ i++; t=0; if(!dend){ if(at) ap(&d,c); else ap(&l,c); } goto have; }
    if(c=='"'){ i++; while(i<n&&s[i]!='"'){ if(ctl(s[i])) return r; if(s[i]=='\\'){ i++; if(i<n&&ctl(s[i])) return r; } i++; } if(i>=n) return r; i++; t=i-b==2?4:3; if(!at){ lq=1; for(int k=b+1;k<i-1;k++) ap(&l,s[k]); } }
    else if(c=='('){ int z=0; do{ if(i>=n) return r; if(s[i]=='\\'){ if(i+1<n&&ctl(s[i+1])) odd|=2; i+=2; continue; } if(ctl(s[i])) return r; if(s[i]=='(') z++; if(s[i]==')') z--; i++; }while(z>0); if(i>n) return r; t=5; }
    else { i++; if(ws(c)){ t=6; if(at&&d.n&&!(lt==1)) dend=1; }
      else if(c=='<'){ t=7; lt++; l.n=0; lq=0; odd&=2; 
        int k=i; while(k<n&&ws(s[k])) k++;
        if(k<n&&s[k]=='@'){ /* §4.4 obs-route = obs-domain-list ":" */ int e=k,z=0; while(e<n&&(z||(s[e]!=':'&&s[e]!='>'))){ if(z&&s[e]=='\\') e++; else if(s[e]=='(') z++; else if(z&&s[e]==')') z--; e++; } if(e>=n||s[e]!=':') return r; r|=4; z=0; int ok=1,need=0,dl=0,gap=0; for(int j=k;j<e;j++){ char g=s[j]; if(z||g=='('){ gap=1; if(ctl(g)) ok=0; if(g=='\\'){ if(ctl(s[++j])) ok=0; } else if(g=='(') z++; else if(g==')') z--; } else if(g=='@'){ if(need||dl) ok=0; need=1; } else if(g==','){ if(need) ok=0; dl=0; } else if(ws(g)) gap=1; else if(g=='.'){ if(need||!dl) ok=0; need=1; } else if(atext(g)){ if(!need&&(!dl||gap)) ok=0; need=0; dl=1; gap=0; } else ok=0; } if(need) ok=0; if(ok) r|=8; i=e+1; } }
      else if(c=='>'){ t=8; lt=2; } else if(c=='@'){ t=2; at++; } else if(c=='.') t=1; else { t=0; odd|=1; words=1; }
      if(!dend&&(t==0||t==1)){ if(at){ ap(&d,c); } else ap(&l,c); } }
    have: dy=may_d[dy][t]; du=must_d[du][t]; if(rejected&&(must_x[du]||odd||words)) return r; if(odd&&at&&!dend&&lt!=2) return r; }
  if(may_f[dy]) r|=1; if(must_f[du]&&!odd&&!words) r|=2;
  text:;
  if(lq) ap(out,'"'); app(out,&l); if(lq) ap(out,'"'); ap(out,'@'); app(out,&d); return r; }
int domok(B*o){ int i=0,st=1; for(int k=o->n-1;k>=0;k--) if(o->b[k]=='@'){i=k;break;} char p='.'; for(i++;i<o->n;i++){ char c=o->b[i]; if(c=='.'?p=='-':((p=='.'&&c=='-')||!ldh(c))) return 0; p=c; } return st&&p!='-'; }
/* 0 fine; 1 accepted outside the grammar; 2 valid but rejected; 3 wrong address; 4 bad obs-route accepted */
int check(const char*s,int n){ B o,e; int a=parse(s,n,&o),r=ref(s,n,&e,!a);
  if(a&&(r&4)&&!(r&8)) return 4;
  if(a&&!(r&1)) return 1;
  if(!a&&(r&2)&&(r&12)!=4&&domok(&e)){ int k=0; while(k<n&&s[k]!='/'&&s[k]!='|') k++; if(k==n) return 2; }
  if(a&&(o.n!=e.n||memcmp(o.b,e.b,o.n))) return 3;
  return 0; }
#ifdef KLEE
#include <klee/klee.h>
int main(){ char s[N]; klee_make_symbolic(s,N,"s"); for(int i=0;i<N;i++) klee_assume(s[i]>0&s[i]!='['); int r=check(s,N);
  if(r==1) klee_report_error("c",1,"INVALID_ACCEPTED","1.err"); if(r==2) klee_report_error("c",2,"VALID_REJECTED","2.err"); if(r==3) klee_report_error("c",3,"WRONG_ADDRESS","3.err"); if(r==4) klee_report_error("c",4,"BAD_ROUTE","4.err"); return 0; }
#else
#include <stdio.h>
#include <stdlib.h>
/* native: "dump alphabet len": verdict+address for every string; "check alphabet len" */
int main(int c,char**v){ const char*A=v[2]; int k=strlen(A),N=atoi(v[3]); long cnt=0; for(int n=1;n<=N;n++){ long t=1; for(int i=0;i<n;i++) t*=k; for(long x=0;x<t;x++){ char s[M]={0}; long y=x; for(int i=n-1;i>=0;i--){ s[i]=A[y%k]; y/=k; } cnt++; if(v[1][0]=='d'){ B o; int a=parse(s,n,&o); if(a) printf("%s\t%.*s\n",s,o.n,o.b); } else { int r=check(s,n); if(r){ B o; int a=parse(s,n,&o); printf("%d\t%s\t%.*s\n",r,s,a?o.n:0,o.b); } } } } fprintf(stderr,"%ld\n",cnt); }
#endif
