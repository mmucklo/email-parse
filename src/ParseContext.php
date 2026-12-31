<?php

namespace Email;

/**
 * Per-parse mutable state for {@see Parse::parse()}.
 *
 * Holds the input snapshot and hoisted config, the state-machine control
 * variables, and the ~24-field address accumulator that the state handlers
 * read and mutate as they walk the input character by character.
 *
 * A fresh instance is created for every parse() call and is never stored on the
 * Parse instance, so the parser stays reentrant: a caller-supplied
 * localPartNormalizer closure may call back into parse() mid-parse without
 * clobbering the outer parse's state.
 *
 * The accumulator uses camelCase property names; the public snake_case output
 * array shape is built separately in {@see Parse::addAddress()} and is
 * unaffected by this object.
 *
 * @internal Implementation detail of {@see Parse}. The field shape is not a
 *           stable API and may change between minor versions.
 */
final class ParseContext
{
    /** Non-ASCII that is not accepted as atext: separators, controls, format characters (ZWNJ/ZWJ excepted). */
    public const UTF8_NOT_ATEXT = '/[^\x00-\x7F\p{L}\p{M}\p{N}\p{P}\p{S}\x{200C}\x{200D}]/u';

    // The per-parse input snapshot and hoisted config (chars, len, multiple,
    // emails, separators, bannedChars, useWhitespaceAsSeparator,
    // allowedWhitespace, allowFolding, options) are immutable for the whole
    // parse — they are declared as
    // `public readonly` constructor-promoted properties (see __construct below).

    /** Index just past the whitespace run last scanned. */
    public int $whitespaceRunEnd = 0;

    // --- Loop control state (state/subState reset per address by parse()). ---

    /** Current parser state. Initialized by the constructor / resetAddress(). */
    public ParserState $state;

    /** Current parser sub-state within an addr-spec. Set by the constructor / resetAddress(). */
    public ParserState $subState;

    /** Current comment nesting depth. */
    public int $commentNestLevel = 0;

    // --- Accumulator fields (reset per address via resetAddress()). ---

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

    /**
     * @param ParserState         $state                    Initial parser state.
     * @param ParserState         $subState                 Initial addr-spec sub-state.
     * @param array<int, string>  $chars                    Input split into characters.
     * @param int                 $len                      Number of characters in $chars.
     * @param bool                $multiple                 Whether multiple addresses are being parsed.
     * @param string              $emails                   Original input string (retained for diagnostic logging).
     * @param array<string, bool> $separators               Separator characters, as a lookup map.
     * @param array<string, bool> $bannedChars              Banned characters, as a lookup map.
     * @param bool                $useWhitespaceAsSeparator Whether whitespace acts as an address separator.
     * @param array<string, bool> $allowedWhitespace        Insignificant (foldable/trimmable) whitespace, as a lookup map.
     * @param bool                $allowFolding             Whether CRLF before WSP is a fold (RFC 5322 §2.2.3); not in strict single mode.
     * @param ParseOptions        $options                  Configuration this parse runs with.
     */
    public function __construct(
        ParserState $state,
        ParserState $subState,
        public readonly array $chars,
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
        // Requiring the initial states + immutable snapshot makes an
        // un-initialized context unrepresentable, and config cannot be mutated by
        // a handler. The accumulator defaults are their reset values.
        $this->state = $state;
        $this->subState = $subState;
    }

    /**
     * Resets every accumulator field to its initial value, reusing the instance
     * for the next address in a multi-address parse (matches the historical
     * "rebuild the $emailAddress array" behaviour).
     *
     * @param ParserState $state    Parser state to start the next address in.
     * @param ParserState $subState Addr-spec sub-state to start it in.
     */
    public function resetAddress(ParserState $state, ParserState $subState): void
    {
        // Loop-control state, reset here so every per-address field has a single
        // source of truth. commentNestLevel in particular has no other reset:
        // leaving it out would let an unterminated comment leak into the next
        // address in a batch, self-healing only because '(' reassigns it to 1.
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
