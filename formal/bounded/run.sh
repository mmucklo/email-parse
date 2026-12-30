#!/usr/bin/env bash
# usage: run.sh <inv|oracle> <A|B|C> <maxLen> [shards]
# Runs check.php in parallel shards; prints violation counts by kind.
set -euo pipefail
mode=$1 alpha=$2 len=$3 shards=${4:-8}
here=$(cd "$(dirname "$0")" && pwd)
php=${PHP:-php}
out=$(mktemp -d)
for ((i = 0; i < shards; i++)); do
    "$php" -d memory_limit=1G "$here/check.php" "$mode" "$alpha" "$len" "$i" "$shards" > "$out/v.$i" 2> "$out/e.$i" &
done
wait
grep -hv '^shard' "$out"/e.* | head -3 || true
cat "$out"/v.* > "$out/all"
inputs=$(grep -ho '[0-9]* inputs' "$out"/e.* | awk '{s += $1} END {print s}')
echo "$mode $alpha$len: $(wc -l < "$out/all") violations over $inputs inputs (raw: $out/all)"
python3 -I -c '
import sys, json, collections
c = collections.Counter((j["k"], j["p"], j["d"] if j["k"] in ("grammar_only", "parser_only") else "") for j in map(json.loads, open(sys.argv[1])))
for k, v in c.most_common(20): print(" ", v, *k)
' "$out/all"
