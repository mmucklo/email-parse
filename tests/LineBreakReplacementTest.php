<?php

declare(strict_types=1);

namespace Email\Tests;

use Email\Parse;
use Email\ParseOptions;

/** ParseOptions::$lineBreakReplacement. */
class LineBreakReplacementTest extends \PHPUnit\Framework\TestCase
{
    /** @return array<int, array{string, string, string, string}> input, and the result with null, ' ' and '' */
    public static function singles(): array
    {
        return [
            ["a@b.com\n", '!', 'a@b.com', 'a@b.com'],
            ["\r\na@b.com", '!', 'a@b.com', 'a@b.com'],
            ["John <a@b.com>\r\n\r\n", '!', 'John|a@b.com', 'John|a@b.com'],
            ["Jo\nhn <a@b.com>", '!', 'Jo hn|a@b.com', 'John|a@b.com'],
            ["Jo\n<a@b.com>", '!', 'Jo|a@b.com', 'Jo|a@b.com'],
            ["\"Jo\nhn\" <a@b.com>", '!', '"Jo hn"|a@b.com', '"John"|a@b.com'],
            ["a@b.com (no\nte)", '!', 'a@b.com', 'a@b.com'],
            ["a@b.com\n(note)", '!', 'a@b.com', 'a@b.com'],
            // A fold is not accidental: only the parser unfolds it (RFC 5322 §2.2.3).
            ["Jo\r\n hn <a@b.com>", 'Jo hn|a@b.com', 'Jo hn|a@b.com', 'Jo hn|a@b.com'],
            ["Jo\r\n\r\n hn <a@b.com>", '!', 'Jo  hn|a@b.com', 'Jo hn|a@b.com'],
            // Inside an address that is unfinished at the line break.
            ["user@exam\nple.com", '!', '!', 'user@example.com'],
            ["user@\nexample.com", '!', 'user@example.com', 'user@example.com'],
            ["user@example.\ncom", '!', '!', 'user@example.com'],
            ["user@example\n.com", '!', '!', 'user@example.com'],
            ["user@my.ex-\nample.com", '!', '!', 'user@my.ex-ample.com'],
            ["user@ex\ram\r\nple.\ncom", '!', '!', 'user@example.com'],
            ["<user@exam\nple.com>", '!', '!', 'user@example.com'],
            ["a@[8.8.\n8.8]", '!', '!', 'a@[8.8.8.8]'],
            // It may be complete: a joined line would change the domain.
            ["a@b.com\nmx", '!', '!', '!'],
            ["a@b.com.\nmx", '!', '!', '!'],
            ["a@[8.8.8.8]\nmx", '!', '!', '!'],
            ["<a@b.com>\nmx", '!', '!', '!'],
            ["user@mail.exam\nple.com", '!', '!', '!'],
            ["us\ner@x.com", '!', '!', '!'],
            ["a@b.com\nc@d.com", '!', '!', '!'],
            ["a@b.com\n<c@d.com>", '!', '!', '!'],
            ["a@b.com\r\nBcc: v@w.com", '!', '!', '!'],
            ["a@host\nBcc: v@w.com", '!', '!', '!'],
        ];
    }

    /** @dataProvider singles */
    public function testSingle(string $input, string $refused, string $spaced, string $joined): void
    {
        foreach ([[null, $refused], [' ', $spaced], ['', $joined]] as [$replacement, $expected]) {
            $options = self::strict()->withLineBreakReplacement($replacement);
            $this->assertSame($expected, self::show((new Parse(null, $options))->parseSingle($input)), json_encode([$input, $replacement]) ?: '');
        }
    }

    /** @return array<int, array{string, bool, string, string, string}> input, whether whitespace separates, and the result with null, ' ' and '' */
    public static function lists(): array
    {
        return [
            ["a@b.com,\nuser@exam\nple.com,\nc@d.com", false, 'a@b.com,!,c@d.com', 'a@b.com,!,c@d.com', 'a@b.com,user@example.com,c@d.com'],
            ["a@b.com,\nJo\nhn <j@x.com>,\nc@d.com", false, 'a@b.com,!,c@d.com', 'a@b.com,Jo hn|j@x.com,c@d.com', 'a@b.com,John|j@x.com,c@d.com'],
            ["a@b.com\nc@d.com", false, '!', '!', '!'],
            ["a@b.com\nmx, c@d.com", false, '!,c@d.com', '!,c@d.com', '!,c@d.com'],
            // Where a line break separates addresses, only an unfinished one is joined.
            ["a@b.com\nuser@exam\nple.com\nc@d.com", true, 'a@b.com,user@exam,!,c@d.com', 'a@b.com,user@exam,!,c@d.com', 'a@b.com,user@example.com,c@d.com'],
            ["a@b.com\nuser\n@example.com", true, 'a@b.com,user@example.com', 'a@b.com,user@example.com', 'a@b.com,user@example.com'],
            ["a@b.com\nmx\nc@d.com", true, 'a@b.com,!,c@d.com', 'a@b.com,!,c@d.com', 'a@b.com,!,c@d.com'],
            ["foo\na@b.com\n", true, '!,a@b.com', '!,a@b.com', '!,a@b.com'],
            ["a@b.com\n(note)\nc@d.com", true, 'a@b.com,c@d.com', 'a@b.com,c@d.com', 'a@b.com,c@d.com'],
            ["<a@host>\n<c@d.com>\r\n", true, 'a@host,c@d.com', 'a@host,c@d.com', 'a@host,c@d.com'],
        ];
    }

    /** @dataProvider lists */
    public function testList(string $input, bool $whitespace, string $refused, string $spaced, string $joined): void
    {
        foreach ([[null, $refused], [' ', $spaced], ['', $joined]] as [$replacement, $expected]) {
            $parser = new Parse(null, self::strict()->withUseWhitespaceAsSeparator($whitespace)->withLineBreakReplacement($replacement));
            $message = json_encode([$input, $replacement]) ?: '';
            $this->assertSame($expected, implode(',', array_map([self::class, 'show'], $parser->parseMultiple($input)->emailAddresses)), $message);
            $this->assertSame($expected, implode(',', array_map([self::class, 'show'], iterator_to_array($parser->parseStream([$input]), false))), $message);
        }
    }

    public function testTextOnANewLineIsRefusedUnlessAllowedExplicitly(): void
    {
        foreach ([new ParseOptions(), ParseOptions::rfc5322()] as $options) {
            $options = $options->withLineBreakReplacement(' ');
            foreach (["a@b.com\nc@d.com", "a@b.com x\r\nBcc: v", "user@exam\nple.com"] as $input) {
                $this->assertTrue((new Parse(null, $options))->parseSingle($input)->invalid, $input);
                $this->assertFalse((new Parse(null, $options->withAllowTextAfterAddress(true)))->parseSingle($input)->invalid, $input);
            }
        }
    }

    public function testCompleteAddressesAreNeverChanged(): void
    {
        mt_srand(1);
        $parts = ['a@b.com', 'Jo <c@d.org>', '"x y"@e.net', '<f@[8.8.8.8]>', 'mx', 'Bcc:', '(c)', '"q"', '.', 'g@h.co.uk'];
        for ($n = 0; $n < 3000; ++$n) {
            $input = '';
            for ($k = mt_rand(2, 6); $k > 0; --$k) {
                $input .= $parts[mt_rand(0, count($parts) - 1)] . ["\n", "\r\n", "\r", ",\n", ', '][mt_rand(0, 4)];
            }
            foreach ([true, false] as $whitespace) {
                $options = self::strict()->withUseWhitespaceAsSeparator($whitespace)->withLineBreakReplacement('');
                foreach ((new Parse(null, $options))->parseMultiple($input)->emailAddresses as $address) {
                    if (!$address->invalid) {
                        $this->assertStringContainsString($address->simpleAddress, $input);
                        $this->assertFalse(strpbrk($address->address, "\r\n"));
                    }
                }
            }
        }
    }

    public function testLinearTime(): void
    {
        foreach (["a\n", "a@b\n", "a@\n", "\"\n", "\r\n\r", "b\n.", "<\n", "a@[\n"] as $unit) {
            foreach (['', ' '] as $replacement) {
                $options = self::strict()->withUseWhitespaceAsSeparator(false)->withLineBreakReplacement($replacement);
                $start = microtime(true);
                (new Parse(null, $options))->parseMultiple('a@b' . str_repeat($unit, 20000));
                $this->assertLessThan(3.0, microtime(true) - $start, json_encode($unit) ?: '');
            }
        }
    }

    public function testOption(): void
    {
        $options = ParseOptions::rfc5322();
        $this->assertNull($options->lineBreakReplacement);
        $spaced = $options->withLineBreakReplacement(' ');
        $this->assertSame(' ', $spaced->withRequireFqdn(true)->lineBreakReplacement);
        $this->assertNull($spaced->withLineBreakReplacement(null)->lineBreakReplacement);

        try {
            $options->withLineBreakReplacement('-');
            $this->fail('accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('must be null', $e->getMessage());
        }
    }

    private static function strict(): ParseOptions
    {
        return ParseOptions::rfc5322()->withAllowNameWithoutAngleAddr(false);
    }

    /** @param \Email\ParsedEmailAddress $address */
    private static function show($address): string
    {
        return $address->invalid ? '!' : ($address->name === '' ? '' : $address->name . '|') . $address->simpleAddress;
    }
}
