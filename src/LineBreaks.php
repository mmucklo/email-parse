<?php

declare(strict_types=1);

namespace Email;

/**
 * Replaces accidental line breaks before the parse (ParseOptions::$lineBreakReplacement).
 * A fold (RFC 5322 §2.2.3) is not one: the parser reads it.
 *
 * @internal
 */
final class LineBreaks
{
    private const BREAKS = '/\r\n(?=[ \t])(*SKIP)(*FAIL)|((?:(?!\r\n[ \t])[\r\n])+)/';
    /** Local part, "@" and domain: RFC 5321 §4.5.3.1. */
    private const MAX_ADDRESS = 320;

    /** Whether a line break that is not a fold has text on both sides. */
    public static function splitText(string $input): bool
    {
        return preg_match(self::BREAKS, trim($input)) === 1;
    }

    /**
     * @param string             $replacement  ' ' between words, '' inside a word
     * @param array<int, string> $separators
     * @param bool               $endsAddress whether whitespace separates addresses, so a line break is accidental only after an unfinished one
     */
    public static function replace(string $input, string $replacement, array $separators, bool $endsAddress): string
    {
        if ($replacement !== '') {
            return $endsAddress ? $input : (string) preg_replace(self::BREAKS, $replacement, $input);
        }

        $delimiters = " \t\r\n<" . implode('', $separators);
        $parts = (array) preg_split(self::BREAKS, $input, -1, PREG_SPLIT_DELIM_CAPTURE);
        $output = (string) $parts[0];
        $word = self::lastWord($output, $delimiters);
        for ($i = 1, $count = count($parts); $i < $count; $i += 2) {
            $next = (string) $parts[$i + 1];
            $nextWord = (string) substr($next, 0, strcspn($next, $delimiters));
            $joined = self::isSplitWord($word, $nextWord, $endsAddress);
            $output .= ($joined ? '' : (string) $parts[$i]) . $next;
            $word = $joined && $nextWord === $next ? $word . $next : self::lastWord($next, $delimiters);
        }

        return $output;
    }

    private static function lastWord(string $text, string $delimiters): string
    {
        return (string) substr($text, strlen($text) - strcspn(strrev($text), $delimiters));
    }

    /** Whether the line break between the words is inside one word. If it may be between two, it stays, and the parser refuses it or ends the address there. */
    private static function isSplitWord(string $word, string $next, bool $endsAddress): bool
    {
        if ($word === '' || $next === '' || $next[0] === '(') {
            return !$endsAddress;
        }
        if (strlen($word) > self::MAX_ADDRESS) {
            return false;
        }
        $at = strrpos($word, '@');
        if ($at === false) {
            return $next[0] === '@' || (!$endsAddress && strpos($next, '@') === false);
        }

        return strpos($next, '@') === false && self::isUnfinishedDomain((string) substr($word, $at + 1), $next);
    }

    /** `exam`, `example.`, `my-` and `[192.0.`, but not `example.com`: a stray line after it would change the domain. */
    private static function isUnfinishedDomain(string $domain, string $next): bool
    {
        if ($domain !== '' && $domain[0] === '[') {
            return strpos($domain, ']') === false;
        }
        if (strpbrk($domain, '()<>[]"') !== false || strpbrk($next, '()[]":;\\') !== false) {
            return false;
        }

        return strpos((string) substr($domain, 0, -1), '.') === false || substr($domain, -1) === '-' || $next[0] === '.';
    }
}
