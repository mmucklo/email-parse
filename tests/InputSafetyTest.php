<?php

declare(strict_types=1);

namespace Email\Tests;

use Email\Parse;
use Email\ParsedEmailAddress;
use Email\ParseErrorCode;
use Email\ParseOptions;
use PHPUnit\Framework\TestCase;

/** Line breaks, list recovery, parse time and look-alike input, under every preset. */
class InputSafetyTest extends TestCase
{
    /** @return array<string, array{ParseOptions}> */
    public static function presets(): array
    {
        return [
            'legacy' => [new ParseOptions()], 'rfc5321' => [ParseOptions::rfc5321()], 'rfc5322' => [ParseOptions::rfc5322()],
            'rfc6531' => [ParseOptions::rfc6531()], 'rfc2822' => [ParseOptions::rfc2822()],
        ];
    }

    /**
     * RFC 5322 §2.2: a bare CR or LF ends a header field.
     *
     * @dataProvider presets
     */
    public function testLineBreaksAreRejected(ParseOptions $o): void
    {
        $p = new Parse(null, $o);
        foreach (["\r\n", "\r", "\n", "\n ", "\r ", "\\\r\n ", "\r\n\r\n "] as $break) {
            foreach ([
                "\"X{$break}Bcc: v\" <a@b.com>" => ParseErrorCode::InvalidCharInQuotedString(),
                "\"x{$break}Bcc: e@e.com\"@b.com" => ParseErrorCode::InvalidCharInQuotedString(),
                "<\"x{$break}y\"@b.com>" => ParseErrorCode::InvalidCharInQuotedString(),
                "a@b.com (x{$break}Bcc: e)" => ParseErrorCode::ControlCharInComment(),
                "(x{$break}y) a@b.com" => ParseErrorCode::ControlCharInComment(),
            ] as $in => $code) {
                $this->assertSame($code, $p->parseSingle($in)->invalidReasonCode, (string) json_encode($in));
                $this->assertSame($code, $p->parseMultiple($in)->emailAddresses[0]->invalidReasonCode, (string) json_encode($in));
            }
            $this->assertFalse(strpbrk($p->parseSingle("X{$break}Bcc: v <a@b.com>")->address, "\r\n"));
        }
    }

    /**
     * RFC 5322 §2.2.3: a fold is CRLF before a space or tab; only the whitespace counts.
     *
     * @dataProvider presets
     */
    public function testFoldsAreUnfolded(ParseOptions $o): void
    {
        foreach ([
            "John\r\n <j@x.com>" => 'John <j@x.com>',
            "John\r\n Doe <j@x.com>" => 'John Doe <j@x.com>',
            "John\r\n\tDoe\r\n <j@x.com>" => "John\tDoe <j@x.com>",
            "\"John\r\n Doe\" <j@x.com>" => 'John Doe <j@x.com>',
            "\"x\r\n y\"@x.com" => '"x y"@x.com',
            "j@x.com\r\n (c)" => 'j@x.com',
            "\r\n j@x.com\r\n " => 'j@x.com',
            "j\r\n @x.com" => 'j@x.com',
            "<j@x.com\r\n >" => 'j@x.com',
        ] as $in => $canonical) {
            foreach ([(new Parse(null, $o))->parseSingle($in), (new Parse(null, $o))->parseMultiple($in)->emailAddresses[0]] as $a) {
                $this->assertSame($canonical, $a->canonical(), (string) json_encode($in));
                $this->assertFalse(strpbrk($a->address . $a->name . $a->simpleAddress, "\r\n"));
            }
        }
        $this->assertSame(['a b'], (new Parse(null, $o))->parseSingle("j@x.com (a\r\n b)")->comments);
        // CR and LF are not whitespace here, so they cannot fold.
        $this->assertTrue((new Parse(null, $o->withAllowedWhitespace([' ', "\t"])))->parseSingle("\"J\r\n D\" <j@x.com>")->invalid);
    }

    /** @dataProvider presets */
    public function testStrayQuoteCostsOneEntry(ParseOptions $o): void
    {
        $p = new Parse(null, $o->withUseWhitespaceAsSeparator(false));
        foreach (['u@x.com"', 'u"v@x.com', '"u@x.com', '<u"@x.com>', 'u@@x.com"', '"J D <u@x.com>', '"u""v', '"u"" "', '"u\\"', 'u@x"\\"y\\"'] as $bad) {
            $this->assertSame([true, false, false], self::verdicts($p->parseMultiple("$bad, a@b.com, Doe <c@d.com>"), 0, $bad), $bad);
            $this->assertSame([false, true], self::verdicts($p->parseMultiple("a@b.com, $bad"), 1, $bad), $bad);
        }
        // The quotes of a later name are not taken for the closing one.
        foreach (['u@x.com"', 'u@[1.2.3.4]"', '<u@x.com>"', 'u@@x.com"'] as $bad) {
            $this->assertSame([true, false, false], self::verdicts($p->parseMultiple("$bad, a@b.com, \"Doe, J\" <c@d.com>"), 0, $bad), $bad);
        }
        $this->assertSame(ParseErrorCode::UnterminatedQuote(), $p->parseMultiple('"u@x.com, a@b.com')->emailAddresses[0]->invalidReasonCode);
        // A quote that closes still hides its content.
        $r = $p->parseMultiple('u@x.com "a, evil@e.com", a@b.com')->emailAddresses;
        $this->assertSame([true, false], [$r[0]->invalid, $r[1]->invalid]);
        $this->assertCount(2, $r);

        $list = array_map(static function (int $i): string {
            return "u$i@x.com";
        }, range(1, 1000));
        $list[9] .= '"';
        $r = (new Parse(null, $o))->parseMultiple(implode(', ', $list))->emailAddresses;
        $this->assertCount(1000, $r);
        $this->assertCount(1, array_filter($r, static function (ParsedEmailAddress $a): bool {
            return $a->invalid;
        }));
    }

    /** Each of these took 10 seconds or more when it was quadratic, and now takes well under one. */
    public function testParseTimeIsLinear(): void
    {
        $start = microtime(true);
        foreach ([new ParseOptions(), ParseOptions::rfc5322()] as $o) {
            $p = new Parse(null, $o);
            foreach (['a(c)\\' => 20000, '<@a,[ ' => 7000, 'a" ,' => 7000, 'a"\\" ,' => 7000, '"" ' => 7000, '<@a,(' => 7000] as $part => $times) {
                $p->parseMultiple(str_repeat($part, $times) . ' <a@b.com>');
            }
        }
        $this->assertLessThan(20.0, microtime(true) - $start);
    }

    /** A whole local@domain is read in one step, unless a separator or banned character is in it. */
    public function testReadingAnAddressInOneStepChangesNothing(): void
    {
        $tokens = ['a', 'john.doe', '.', '..', '@', '@b.com', '@b-.com', 'a@b.com', 'x@y.co.uk', ' ', ',', '<', '>', '"', '"a b"', '(c)', '\\', '/', "\r\n ", "\n", "\u{e9}", "\xE9", '[8.8.8.8]', 'J D'];
        mt_srand(1);
        $read = 0;
        foreach ([new ParseOptions(), ParseOptions::rfc5322(), ParseOptions::rfc6531()] as $o) {
            $atOnce = new Parse(null, $o);
            $stepwise = new Parse(null, $o->withBannedChars(['@'])); // no effect but to prevent that
            for ($i = 0; $i < 1500; ++$i) {
                $input = '';
                for ($n = mt_rand(1, 8); $n > 0; --$n) {
                    $input .= $tokens[mt_rand(0, count($tokens) - 1)];
                }
                $this->assertSame($stepwise->parseMultiple($input)->toArray(), $atOnce->parseMultiple($input)->toArray(), bin2hex($input));
                $single = $atOnce->parseSingle($input);
                $this->assertSame($stepwise->parseSingle($input)->toArray(), $single->toArray(), bin2hex($input));
                $read += $single->invalid ? 0 : 1;
            }
        }
        $this->assertTrue($read > 50);
    }

    /** Offsets count characters, which take several bytes in some encodings. */
    public function testOffsetsInOtherEncodings(): void
    {
        $list = '"J\u{f6}rg, M" <j@b.com>, c@d.com';
        foreach (['UTF-16LE', 'ISO-8859-1', 'SJIS'] as $encoding) {
            $input = (string) mb_convert_encoding('SJIS' === $encoding ? 'a@b.com, c@d.com' : $list, $encoding, 'UTF-8');
            $expected = (new Parse(null, (new ParseOptions())->withBannedChars(['@'])))->parseMultiple($input, $encoding)->toArray();
            $this->assertSame($expected, (new Parse())->parseMultiple($input, $encoding)->toArray(), $encoding);
        }
        // PHP returns this '@' as the five bytes `+AEA-`, though the input has one byte per character.
        $this->assertTrue((new Parse())->parseSingle('a@b.com', 'UTF-7')->invalid);
    }

    public function testInvisibleJoiners(): void
    {
        foreach (["a\u{200d}b", "a\u{200c}b", "\u{915}\u{94d}\u{200d}\u{937}"] as $local) {
            foreach ([new ParseOptions(), ParseOptions::rfc5322()->withAllowUtf8LocalPart(true)] as $o) {
                $p = new Parse(null, $o);
                $this->assertSame(ParseErrorCode::LocalPartContainsInvalidChars(), $p->parseSingle("$local@x.com")->invalidReasonCode);
                $quoted = $p->parseSingle("\"$local\"@x.com");
                $this->assertSame("\"$local\"@x.com", $quoted->canonical());
            }
            $this->assertSame("$local@x.com", (new Parse(null, ParseOptions::rfc6531()))->parseSingle("$local@x.com")->canonical());
        }
        foreach (["\u{1F600}", "o\u{2019}neil", "\u{939}\u{93f}\u{928}\u{94d}\u{926}\u{940}"] as $local) {
            $this->assertFalse((new Parse())->parseSingle("$local@x.com")->invalid);
        }
    }

    /** @dataProvider presets */
    public function testIpv4CompatibleAddressesAreNotGlobal(ParseOptions $o): void
    {
        foreach (['::127.0.0.1', '::8.8.8.8', '::7f00:1', '::808:808', '::1', '::', '0:0:0:0:0:0:127.0.0.1'] as $ip) {
            $this->assertSame(ParseErrorCode::Ipv6NotInGlobalRange(), (new Parse(null, $o))->parseSingle("a@[IPv6:$ip]")->invalidReasonCode, $ip);
            $this->assertFalse((new Parse(null, $o->withValidateIpGlobalRange(false)))->parseSingle("a@[IPv6:$ip]")->invalid, $ip);
        }
        $this->assertFalse((new Parse(null, $o))->parseSingle('a@[IPv6:2607:f8b0::1.2.3.4]')->invalid);
    }

    /**
     * @return list<bool> whether each entry is invalid
     */
    private static function verdicts(\Email\ParseResult $r, int $at, string $bad): array
    {
        self::assertSame($bad, $r->emailAddresses[$at]->originalAddress);

        return array_map(static function (ParsedEmailAddress $a): bool {
            return $a->invalid;
        }, array_values($r->emailAddresses));
    }
}
