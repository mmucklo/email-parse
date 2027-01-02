<?php
// Prints "input TAB simpleAddress" for every accepted string of up to maxLen
// bytes, in the format of `port d`. usage: php dump.php <alphabet> <maxLen>
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
[, $alphabet, $max] = $argv;
$k = strlen($alphabet);
$parser = new Email\Parse(null, Email\ParseOptions::rfc5322()
    ->withAllowUtf8Domain(false)->withRejectTrailingDot(true)->withAllowNameWithoutAngleAddr(false)->withAllowTextAfterAddress(true));
for ($n = 1; $n <= (int) $max; $n++) {
    for ($x = 0, $total = $k ** $n; $x < $total; $x++) {
        for ($s = '', $y = $x, $i = 0; $i < $n; $i++, $y = intdiv($y, $k)) {
            $s = $alphabet[$y % $k] . $s;
        }
        $r = $parser->parseSingle($s);
        if (!$r->invalid) {
            echo $s, "\t", $r->simpleAddress, "\n";
        }
    }
}
