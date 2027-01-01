<?php

declare(strict_types=1);

namespace Email\Tests;

use Email\Parse;
use Email\ParseOptions;
use PHPUnit\Framework\TestCase;

/**
 * Keeps formal/z3/model.py in step with the parser: replays the model's
 * verdict for every string of up to five tokens against parseSingle() under
 * rfc5322(), with the rules that 3.10 defers to 4.0 set. Runs without Z3; after changing either, regenerate the golden
 * file from formal/z3/ with `python3 check.py golden`.
 */
class Z3ModelDriftTest extends TestCase
{
    private const GOLDEN = __DIR__ . '/../formal/z3/mailbox.golden';

    private const TEXT = ['a' => 'a', '.' => '.', '@' => '@', 'Q' => '"q"', 'E' => '""', 'C' => '(c)', 'S' => ' ', '<' => '<', '>' => '>', 'L' => '[1.1.1.1]'];

    public function testParserMatchesModel(): void
    {
        $lines = file(self::GOLDEN, FILE_IGNORE_NEW_LINES) ?: [];
        [$tokens, $max] = explode("\t", (string) array_shift($lines));
        $this->assertSame(array_map('strval', array_keys(self::TEXT)), str_split($tokens));
        $accepted = array_fill_keys($lines, true);

        $parser = new Parse(null, RulesOf40::apply(ParseOptions::rfc5322())->withAllowTextAfterAddress(true));
        $level = [''];
        $mismatches = [];
        for ($len = 1; $len <= (int) $max; ++$len) {
            $next = [];
            foreach ($level as $prefix) {
                foreach (self::TEXT as $token => $_) {
                    $word = $prefix . $token;
                    $next[] = $word;
                    $r = $parser->parseSingle(strtr($word, self::TEXT));
                    if ($r->invalid === isset($accepted[$word]) && count($mismatches) < 20) {
                        $mismatches[] = $word . ': parser ' . ($r->invalid ? 'rejects (' . $r->invalidReasonCode?->value . ')' : 'accepts');
                    }
                }
            }
            $level = $next;
        }

        $this->assertCount(10 ** (int) $max, $level);
        $this->assertSame([], $mismatches);
    }
}
