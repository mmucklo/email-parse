<?php

declare(strict_types=1);

namespace Email\Tests;

use Email\Parse;
use Email\ParseErrorCode;
use Email\ParseOptions;
use PHPUnit\Framework\TestCase;

/**
 * Keeps formal/lean/ParserModel.lean in step with the parser: replays the
 * model's verdicts (formal/lean/ParserModel.golden) against parseSingle()
 * under rfc5321(), with the rules that 3.10 defers to 4.0 set. Runs without Lean; after changing either, regenerate the
 * golden file from formal/lean/ with `lean --run ParserModel.lean ParserModel.golden`.
 */
class LeanModelDriftTest extends TestCase
{
    private const GOLDEN = __DIR__ . '/../formal/lean/ParserModel.golden';

    /** The parser's verdicts for an address-literal the model leaves to the IP check. */
    private const IP_CODES = [ParseErrorCode::InvalidIpAddress, ParseErrorCode::IpNotInGlobalRange, ParseErrorCode::Ipv6NotInGlobalRange];

    public function testParserMatchesModel(): void
    {
        /** @var list<list<list<string>>> $families */
        $families = [];
        $total = null;
        /** @var array<string, array{string, ?string}> $expected */
        $expected = [];
        foreach (file(self::GOLDEN, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $f = explode("\t", $line);
            if ('family' === $f[0]) {
                $family = [];
                foreach ((array) json_decode($f[1], true, 512, JSON_THROW_ON_ERROR) as $list) {
                    $family[] = array_map('strval', array_values((array) $list));
                }
                $families[] = $family;
            } elseif ('total' === $f[0]) {
                $total = (int) $f[1];
            } elseif (in_array($f[0], ['A', 'O', 'I'], true)) {
                $input = (string) json_decode($f[1], false, 512, JSON_THROW_ON_ERROR);
                $ip = 'I' === $f[0] ? (string) json_decode($f[2], false, 512, JSON_THROW_ON_ERROR) : null;
                $expected[$input] = [$f[0], $ip];
            }
        }
        $this->assertNotSame([], $families);

        $parser = new Parse(null, RulesOf40::apply(ParseOptions::rfc5321()));
        $count = 0;
        $mismatches = [];
        foreach ($families as $lists) {
            foreach ($this->expand($lists) as $input) {
                ++$count;
                [$verdict, $ip] = $expected[$input] ?? ['R', null];
                if ('O' === $verdict) {
                    continue;
                }
                $r = $parser->parseSingle($input);
                if ('A' === $verdict) {
                    $ok = !$r->invalid;
                } elseif ('I' === $verdict) {
                    $ok = $r->ip === $ip && (!$r->invalid || in_array($r->invalidReasonCode, self::IP_CODES, true));
                } else {
                    $ok = $r->invalid;
                }
                if (!$ok && count($mismatches) < 20) {
                    $mismatches[] = sprintf('%s: model %s, parser %s', json_encode($input), $verdict, $r->invalid ? 'rejects (' . $r->invalidReasonCode?->value . ')' : 'accepts');
                }
            }
        }

        $this->assertSame($total, $count, 'input count differs from the golden header');
        $this->assertSame([], $mismatches);
    }

    /**
     * Every concatenation picking one string from each list, in order.
     *
     * @param list<list<string>> $lists
     *
     * @return iterable<string>
     */
    private function expand(array $lists): iterable
    {
        if ([] === $lists) {
            yield '';

            return;
        }
        $head = array_shift($lists);
        $rest = iterator_to_array($this->expand($lists), false);
        foreach ($head as $x) {
            foreach ($rest as $y) {
                yield $x . $y;
            }
        }
    }
}
