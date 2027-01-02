<?php

namespace Email;

/**
 * State of one parse: the input, its configuration, and what was read of the
 * current address. Each parse has its own, so a localPartNormalizer callback can
 * use the parser that called it.
 *
 * @internal
 */
final class ParseContext
{
    /** atext (RFC 5322 §3.2.3), for a character class delimited with `/`. */
    public const ATEXT_CLASS = 'A-Za-z0-9!#$%&\'*+\-\/=?^_`{|}~';

    /** Index just past the whitespace run last scanned. */
    public int $whitespaceRunEnd = 0;

    /** The last '"' looked up by Parse::closingQuote(), and the quote that closes it. */
    public int $quoteStart = 0;

    public int $quoteEnd = 0;

    // --- Position in the state machine ---

    public ParserState $state;

    /** Part of the address being read. */
    public ParserState $subState;

    /** Current comment nesting depth. */
    public int $commentNestLevel = 0;

    // --- The current address, cleared by resetAddress() ---

    /** Raw address as given, comments included. */
    public string $originalAddress = '';

    /** Display name without quotes. */
    public string $nameParsed = '';

    /** Local-part without quotes. */
    public string $localPartParsed = '';

    /** Domain after '@' (may be Unicode/U-label). */
    public string $domain = '';

    /** Punycode A-label domain, populated when it differs from $domain. */
    public ?string $domainAscii = null;

    /** IP address if a domain-literal was used. */
    public string $ip = '';

    public bool $invalid = false;

    public ?string $invalidReason = null;

    public ?ParseErrorCode $invalidReasonCode = null;

    public bool $localPartQuoted = false;

    public bool $nameQuoted = false;

    public bool $addressTempQuoted = false;

    /**
     * True for exactly the character after a closing quote, so atext / a second
     * quote directly abutting a quoted-string can be rejected.
     */
    public bool $afterClosingQuote = false;

    /**
     * An atom directly precedes a quoted word (`a"b"`). Valid between phrase
     * words (RFC 5322 §3.2.5, CFWS optional); invalid once '@' confirms a local
     * part, where words join only with '.' (§3.4.1).
     */
    public bool $atomBeforeQuote = false;

    /** A '.' opened a local part that contains a quoted word (`."a"@x`). */
    public bool $localLeadingDot = false;

    /**
     * A quoted word is joined by '.' to another word (`"a".b`, `a."b"`): an
     * obs-local-part only (RFC 5322 §4.4); RFC 5321 §4.1.2 has no such form.
     */
    public bool $localMixedWords = false;

    public string $quoteTemp = '';

    public string $addressTemp = '';

    public int $addressTempPeriod = 0;

    public ?string $specialCharInSubstate = null;

    public string $commentTemp = '';

    /**
     * True for the character following an unescaped backslash inside a comment
     * (RFC 5322 §3.2.1 quoted-pair: "\)" and "\(" are literal, not structural).
     */
    public bool $commentEscaped = false;

    /**
     * True just after a comment closes mid-atom in the local part (atext already
     * accumulated), so the very next character can be inspected.
     */
    public bool $commentAfterLocalAtext = false;

    /**
     * Set when atext resumes the atom after such a comment. Whether that is an
     * error depends on what the token turns out to be: the local part of an
     * addr-spec (resolved at '@' → reject, RFC 5322 §3.2.3) or a display-name
     * phrase where "word CFWS word" is legal (resolved at '<' → clear).
     */
    public bool $localAtomSplitByComment = false;

    /** @var array<int, string> Extracted RFC 5322 comments. */
    public array $comments = [];

    /**
     * True while the parser is inside angle-addr (between `<` and `>`).
     * Used to gate obs-route detection per RFC 5322 §4.4.
     */
    public bool $inAngleAddr = false;

    /** True once `<` opened an angle-addr; unlike inAngleAddr, `>` keeps it. */
    public bool $hadAngleAddr = false;

    /**
     * True while the last local-part token is a '.', across CFWS (`"a". @b`).
     */
    public bool $localAfterDot = false;

    /**
     * True just after a comment that followed a domain atom (`a@b(c)`).
     */
    public bool $commentAfterDomainAtext = false;

    /** A display-name word was read, even an empty one (`""`). */
    public bool $nameHasWord = false;

    /** A bare CR or LF and a comment follow the name so far. */
    public bool $nameLineBreak = false;

    /** Some display-name word is quoted; nameQuoted describes the last one. */
    public bool $nameHasQuoted = false;

    /** A non-atext character was read outside quotes before '<' or '@'. */
    public bool $nameHasNonAtext = false;

    /** Such a character was a control. */
    public bool $nameHasControl = false;

    /** @var array<int, int> Offsets of unquoted backslashes in nameParsed. */
    public array $nameBackslashes = [];

    /** @var array<int, int> Offsets of unquoted backslashes in addressTemp. */
    public array $tempBackslashes = [];

    /** @var array<int, true> Offsets in the pending word where a comment stood. */
    public array $tempGaps = [];

    /** Text directly follows a quoted word (`"a"b`): invalid once '@' confirms a local part. */
    public bool $atextAfterQuote = false;

    /** The next character in a quoted-string is the target of a quoted-pair. */
    public bool $quoteEscaped = false;

    /** Inside a domain literal of a source route. */
    public bool $routeInLiteral = false;

    /** Whether the source route reaches its end; null until a separator asks. */
    public ?bool $routeCloses = null;

    /** Where skip-ahead stands: inside a quoted-string, comment or domain literal. Set by enterSkipAhead(). */
    public bool $skipQuote = false;

    public bool $skipLiteral = false;

    public int $skipCommentLevel = 0;

    public bool $skipEscaped = false;

    /**
     * Accumulates the obs-route prefix (everything between `<` and the
     * terminating `:`) when ParseOptions::$allowObsRoute is true.
     * Empty string when no obs-route was seen.
     */
    public string $obsRoute = '';

    /** Separators and banned characters that Parse::ADDR_SPEC would read over; null until asked. */
    public ?string $addrSpecStops = null;

    /**
     * @param ParserState         $state                    Initial parser state.
     * @param ParserState         $subState                 Initial addr-spec sub-state.
     * @param array<int, string>  $chars                    Input split into characters.
     * @param string              $ascii                    $chars with one byte each, 0x80 for any longer one, so that string functions can search by offset.
     * @param bool                $malformed                Whether the input is not valid UTF-8, so that each character must be checked.
     * @param int                 $len                      Number of characters in $chars.
     * @param bool                $multiple                 Whether multiple addresses are being parsed.
     * @param string              $emails                   Original input string (retained for diagnostic logging).
     * @param array<string, bool> $separators               Separator characters, as a lookup map.
     * @param array<string, bool> $bannedChars              Banned characters, as a lookup map.
     * @param bool                $useWhitespaceAsSeparator Whether whitespace acts as an address separator.
     * @param array<string, bool> $allowedWhitespace        Insignificant (foldable/trimmable) whitespace, as a lookup map.
     * @param bool                $allowFolding             Whether CRLF before WSP is a fold (RFC 5322 §2.2.3): CR and LF are whitespace in the options.
     * @param ParseOptions        $options                  Configuration this parse runs with.
     */
    public function __construct(
        ParserState $state,
        ParserState $subState,
        public readonly array $chars,
        public readonly string $ascii,
        public readonly bool $malformed,
        public readonly int $len,
        public readonly bool $multiple,
        public readonly string $emails,
        public readonly array $separators,
        public readonly array $bannedChars,
        public readonly bool $useWhitespaceAsSeparator,
        public readonly array $allowedWhitespace,
        public readonly bool $allowFolding,
        public readonly ParseOptions $options,
    ) {
        $this->state = $state;
        $this->subState = $subState;
    }

    /**
     * Clears the current address for the next one of the list. The skip fields are
     * left out: enterSkipAhead() sets them all.
     *
     * @param ParserState $state    Parser state to start the next address in.
     * @param ParserState $subState Addr-spec sub-state to start it in.
     */
    public function resetAddress(ParserState $state, ParserState $subState): void
    {
        $this->state = $state;
        $this->subState = $subState;
        $this->commentNestLevel = 0;

        $this->originalAddress = '';
        $this->nameParsed = '';
        $this->localPartParsed = '';
        $this->domain = '';
        $this->domainAscii = null;
        $this->ip = '';
        $this->invalid = false;
        $this->invalidReason = null;
        $this->invalidReasonCode = null;
        $this->localPartQuoted = false;
        $this->nameQuoted = false;
        $this->addressTempQuoted = false;
        $this->afterClosingQuote = false;
        $this->atomBeforeQuote = false;
        $this->localLeadingDot = false;
        $this->localMixedWords = false;
        $this->quoteTemp = '';
        $this->addressTemp = '';
        $this->addressTempPeriod = 0;
        $this->specialCharInSubstate = null;
        $this->commentTemp = '';
        $this->commentEscaped = false;
        $this->commentAfterLocalAtext = false;
        $this->localAtomSplitByComment = false;
        $this->comments = [];
        $this->inAngleAddr = false;
        $this->hadAngleAddr = false;
        $this->localAfterDot = false;
        $this->commentAfterDomainAtext = false;
        $this->nameHasWord = false;
        $this->nameLineBreak = false;
        $this->nameHasQuoted = false;
        $this->nameHasNonAtext = false;
        $this->nameHasControl = false;
        $this->nameBackslashes = [];
        $this->tempBackslashes = [];
        $this->tempGaps = [];
        $this->atextAfterQuote = false;
        $this->quoteEscaped = false;
        $this->routeInLiteral = false;
        $this->routeCloses = null;
        $this->obsRoute = '';
    }

    /**
     * Non-ASCII that is not accepted as atext: separators, controls and format
     * characters. Some scripts need two of these, the joiners ZWNJ and ZWJ (RFC 5892
     * Appendix A).
     *
     * @return non-empty-string
     */
    public static function notAtext(bool $allowJoiners): string
    {
        return '/[^\x00-\x7F\p{L}\p{M}\p{N}\p{P}\p{S}' . ($allowJoiners ? '\x{200C}\x{200D}' : '') . ']/u';
    }

    /** Marks the address invalid. A later call replaces the reason. */
    public function fail(?string $reason, ?ParseErrorCode $code): void
    {
        $this->invalid = true;
        $this->invalidReason = $reason;
        $this->invalidReasonCode = $code;
    }

    /** A closed quoted word is part of the local part being read (RFC 5322 §3.4.1). */
    public function flushQuoteToLocalPart(): void
    {
        if ($this->quoteTemp !== '') {
            $this->localPartParsed .= $this->quoteTemp;
            $this->quoteTemp = '';
            $this->localPartQuoted = true;
        }
    }

    /** A closed quoted word is followed by more text, which is a name or a local part. */
    public function flushQuoteToWord(): void
    {
        if ($this->quoteTemp !== '') {
            $this->addressTemp .= $this->quoteTemp;
            $this->addressTempQuoted = true;
            $this->quoteTemp = '';
        }
    }
}
