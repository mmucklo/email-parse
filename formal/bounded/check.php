<?php
// Exhaustive bounded check: every string up to maxLen over a small alphabet,
// through every preset. Prints one JSON line per violation.
// usage: php check.php <inv|oracle> <A|B|C> <maxLen> [shard shards] [root]
$mode = $argv[1] ?? ''; $alpha = $argv[2] ?? ''; $maxLen = $argv[3] ?? '';
$shard = $argv[4] ?? 0; $shards = $argv[5] ?? 1; $root = $argv[6] ?? dirname(__DIR__, 2);
if (!in_array($mode, ['inv', 'oracle'], true) || !in_array($alpha, ['A', 'B', 'C'], true) || (int) $maxLen < 1) {
    fwrite(STDERR, "usage: php check.php <inv|oracle> <A|B|C> <maxLen> [shard shards] [root]\n");
    exit(2);
}
[$maxLen, $shard, $shards] = [(int) $maxLen, (int) $shard, (int) $shards];
set_error_handler(function ($no, $str, $file, $line) {
    if ($no & (E_USER_DEPRECATED | E_DEPRECATED)) return true;
    throw new ErrorException($str, 0, $no, $file, $line);
});
require "$root/vendor/autoload.php";
// Load Email\ from <root>/src even when vendor belongs to another checkout.
spl_autoload_register(function ($c) use ($root) {
    if (str_starts_with($c, 'Email\\')) { $f = "$root/src/" . str_replace('\\', '/', substr($c, 6)) . '.php'; if (is_file($f)) require $f; }
}, true, true);
use Email\Parse; use Email\ParseOptions;
if (!str_starts_with((new ReflectionClass(Parse::class))->getFileName(), realpath($root) . '/src/')) { fwrite(STDERR, "WRONG SOURCE\n"); exit(3); }

$ALPHA = [
  'A' => ['a','1','.','@','"','\\',' ','(',')','<','>',',','[',']',':','-','é','!',';'],
  'B' => ['a','1','.','@','"','\\','[',']','-','!'],
  'C' => ['a','0','.','@','"','\\',' ',',','<','>'],
][$alpha];
$k = count($ALPHA);
$presets = ['legacy' => new ParseOptions(), '5321' => ParseOptions::rfc5321(), '5322' => ParseOptions::rfc5322(),
            '6531' => ParseOptions::rfc6531(), '2822' => ParseOptions::rfc2822()];
if ($mode === 'oracle') {
    // Explicit, or 3.10 only warns about what these rules reject.
    $presets = array_map(fn ($o) => $o->withRejectTrailingDot($o->rejectTrailingDot)->withAllowObsLocalPart($o->allowObsLocalPart), $presets);
}
$parsers = array_map(fn ($o) => new Parse(null, $o), $presets);

// RFC 5322 §3.4.1 addr-spec without CFWS (alphabet B has no WSP or parens).
$atext = "[A-Za-z0-9!#$%&'*+\\/=?^_`{|}~-]";
$atom = "$atext+";
$dotAtom = "$atom(?:\\.$atom)*";
$quoted = '"(?:[\x21\x23-\x5b\x5d-\x7e]|\\\\[\x20-\x7e\x09])*"';
$word = "(?:$atom|$quoted)";
$dlit = '\[[\x21-\x5a\x5e-\x7e]*\]';
$ORACLE = [
  '5321' => "/\\A(?:$dotAtom|$quoted)@(?:$dotAtom|$dlit)\\z/",            // §4.1.2 Dot-string / Quoted-string
  '5322' => "/\\A(?:$word(?:\\.$word)*)@(?:$dotAtom|$dlit)\\z/",           // §3.4.1 + §4.4 obs-local-part
];
$out = fn (string $kind, string $in, string $p, string $d = '') => print(json_encode(['k' => $kind, 'p' => $p, 'in' => $in, 'd' => $d], JSON_UNESCAPED_UNICODE) . "\n");
$decode = fn (string $s) => preg_replace('/\\\\(.)/s', '$1', $s);

$n = 0;
for ($len = 1; $len <= $maxLen; $len++) {
  $total = $k ** $len;
  for ($idx = $shard; $idx < $total; $idx += $shards) {
    $s = ''; $t = $idx;
    for ($j = 0; $j < $len; $j++) { $s = $ALPHA[$t % $k] . $s; $t = intdiv($t, $k); }
    $n++;
    foreach ($parsers as $pn => $p) {
      try {
        $one = $p->parseSingle($s);
        if ($mode === 'oracle') {
          if (!isset($ORACLE[$pn])) continue;
          $g = preg_match($ORACLE[$pn], $s) === 1;
          if ($g !== !$one->invalid) $out($g ? 'grammar_only' : 'parser_only', $s, $pn, $one->invalidReasonCode?->value ?? '');
          continue;
        }
        // API agreement: array shim, typed single, typed multiple, stream.
        if ($p->parse($s, false) !== $one->toArray()) $out('single_api', $s, $pn);
        $many = $p->parseMultiple($s);
        if ($p->parse($s, true) !== $many->toArray()) $out('multi_api', $s, $pn);
        $streamed = array_map(fn ($a) => $a->toArray(), iterator_to_array($p->parseStream([$s]), false));
        if ($streamed !== $many->toArray()['email_addresses']) $out('stream_api', $s, $pn);
        // No state carried between parses on a reused instance.
        if ((new Parse(null, $presets[$pn]))->parseSingle($s)->toArray() !== $one->toArray()) $out('state_leak', $s, $pn);
        if ($one->invalid) continue;
        // simpleAddress is a fixed point.
        $re = $p->parseSingle($one->simpleAddress);
        if ($re->invalid || $re->simpleAddress !== $one->simpleAddress) $out('simple_fixpoint', $s, $pn, $re->invalidReasonCode?->value ?? $re->simpleAddress);
        // canonical(): re-parses, same mailbox, idempotent.
        $c = $one->canonical();
        $rc = $p->parseSingle($c);
        if ($rc->invalid) $out('canon_invalid', $s, $pn, $c . ' ' . ($rc->invalidReasonCode?->value ?? ''));
        elseif ($decode($rc->localPartParsed) !== $decode($one->localPartParsed) || $rc->domainPart !== $one->domainPart) $out('canon_mailbox', $s, $pn, $c);
        elseif ($rc->canonical() !== $c) $out('canon_idem', $s, $pn, $c . ' -> ' . $rc->canonical());
        // RFC 5321 §4.5.3.1 limits under the 5321 preset.
        if ($pn === '5321' && (strlen($one->simpleAddress) > 254 || strlen($decode($one->localPartParsed)) > 64)) $out('length', $s, $pn);
      } catch (\Throwable $e) {
        $out('exception', $s, $pn, get_class($e) . ': ' . $e->getMessage());
      }
    }
  }
}
fwrite(STDERR, "shard $shard: $n inputs\n");
