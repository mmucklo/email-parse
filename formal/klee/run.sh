#!/usr/bin/env bash
# usage: run.sh compare | run.sh klee <bytes> [seconds]
# compare: the C port against the PHP parser on three alphabets (needs gcc, php).
# klee:    every input of exactly <bytes> bytes, in the klee/klee Docker image.
set -euo pipefail
cd "$(dirname "$0")"
python3 -B tables.py
case ${1:-} in
compare)
    bin=$(mktemp -d); gcc -O2 -w -o "$bin/port" port.c
    for a in 'a.@"\ ()<>:,' $'a@"\t\r\x01-/<>;' $'a@(\\)\x01\x7f:<,'; do
        "$bin/port" d "$a" 5 > "$bin/c"; "${PHP:-php}" dump.php "$a" 5 > "$bin/php"
        cmp "$bin/c" "$bin/php" && echo same
        "$bin/port" check "$a" 6
    done ;;
klee)
    docker run --rm --ulimit stack=-1 -v "$PWD:/w:ro" klee/klee:latest bash -lc "
        cd /tmp && clang -I /home/klee/klee_src/include -I /w -DKLEE -DN=$2 -emit-llvm -c -g -O1 -Xclang -disable-llvm-passes -w /w/port.c -o p.bc &&
        klee --max-time=${3:-3600}s --max-memory=6000 --emit-all-errors --libc=klee --search=dfs --only-output-states-covering-new --output-dir=/tmp/o p.bc 2>&1 | grep 'done:\|HaltTimer\|INVALID\|REJECTED\|WRONG\|ROUTE' | sort | uniq -c
        for e in /tmp/o/*.err; do [ -e \"\$e\" ] && ktest-tool \"\${e%%.*}.ktest\" | grep 'data:'; done; true" ;;
*) sed -n '2,4p' "$0"; exit 2 ;;
esac
