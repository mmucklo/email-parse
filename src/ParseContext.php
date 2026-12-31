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
 * The accumulator property names mirror the historical $emailAddress array keys
 * so they thread through the validation helpers unchanged; the public output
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

    // --- Per-parse input snapshot and hoisted config (set once in parse(),
    //     never reset between addresses). ---

    /** @var array<int, string> The input split into characters (see parse()). */
    public $chars = [];

    /** Number of characters in $chars.
     * @var int */
    public $len = 0;

    /** Whether multiple addresses are being parsed.
     * @var bool */
    public $multiple = true;

    /** The original input string, retained for diagnostic logging.
     * @var string */
    public $emails = '';

    /** @var array<string, bool> Separator characters, as a lookup map. */
    public $separators = [];

    /** @var array<string, bool> Banned characters, as a lookup map. */
    public $bannedChars = [];

    /** Whether whitespace acts as an address separator.
     * @var bool */
    public $useWhitespaceAsSeparator = false;

    /** @var array<string, bool> Insignificant (foldable/trimmable) whitespace, as a lookup map. */
    public $allowedWhitespace = [];

    /**
     * @var bool
     * Whether CRLF before WSP is a fold (RFC 5322 §2.2.3); not in strict single mode.
     */
    public $allowFolding = false;

    /**
     * @var ParseOptions
     * Configuration this parse runs with.
     */
    public $options;

    /**
     * @var int
     * Index just past the whitespace run last scanned.
     */
    public $whitespace_run_end = 0;

    // --- Loop control state (state/subState reset per address by parse()). ---
    /** Current parser state (one of Parse::STATE_*).
     * @var int */
    public $state = 0;

    /**
     * Current parser sub-state within an addr-spec (one of Parse::STATE_*).
     * Initialized by the constructor / resetAddress(); the literal 0 default is
     * STATE_TRIM, not a valid starting sub-state (which is STATE_START), so it
     * must never be relied on un-initialized.
     * @var int
     */
    public $subState = 0;

    /** Current comment nesting depth.
     * @var int */
    public $commentNestLevel = 0;

    // --- Accumulator fields (reset per address via resetAddress()). ---
    /** Raw address as given, comments included.
     * @var string */
    public $original_address = '';

    /** Display name without quotes.
     * @var string */
    public $name_parsed = '';

    /** Local-part without quotes.
     * @var string */
    public $local_part_parsed = '';

    /** Domain after '@' (may be Unicode/U-label).
     * @var string */
    public $domain = '';

    /** Punycode A-label domain, populated when it differs from $domain.
     * @var string|null */
    public $domain_ascii;

    /** IP address if a domain-literal was used.
     * @var string */
    public $ip = '';

    /**
     * @var bool
     */
    public $invalid = false;

    /**
     * @var string|null
     */
    public $invalid_reason;

    /**
     * @var \Email\ParseErrorCode|null
     */
    public $invalid_reason_code;

    /**
     * @var bool
     */
    public $local_part_quoted = false;

    /**
     * @var bool
     */
    public $name_quoted = false;

    /**
     * @var bool
     */
    public $address_temp_quoted = false;

    /**
     * True for exactly the character after a closing quote, so atext / a second
     * quote directly abutting a quoted-string can be rejected.
     * @var bool
     */
    public $after_closing_quote = false;

    /**
     * An atom directly precedes a quoted word (`a"b"`). Valid between phrase
     * words (RFC 5322 §3.2.5, CFWS optional); invalid once '@' confirms a local
     * part, where words join only with '.' (§3.4.1).
     * @var bool
     */
    public $atom_before_quote = false;

    /** A '.' opened a local part that contains a quoted word (`."a"@x`).
     * @var bool */
    public $local_leading_dot = false;

    /**
     * A quoted word is joined by '.' to another word (`"a".b`, `a."b"`): an
     * obs-local-part only (RFC 5322 §4.4); RFC 5321 §4.1.2 has no such form.
     * @var bool
     */
    public $local_mixed_words = false;

    /**
     * @var string
     */
    public $quote_temp = '';

    /**
     * @var string
     */
    public $address_temp = '';

    /**
     * @var int
     */
    public $address_temp_period = 0;

    /**
     * @var string|null
     */
    public $special_char_in_substate;

    /**
     * @var string
     */
    public $comment_temp = '';

    /**
     * True for the character following an unescaped backslash inside a comment
     * (RFC 5322 §3.2.1 quoted-pair: "\)" and "\(" are literal, not structural).
     * @var bool
     */
    public $comment_escaped = false;

    /**
     * True just after a comment closes mid-atom in the local part (atext already
     * accumulated), so the very next character can be inspected.
     * @var bool
     */
    public $comment_after_local_atext = false;

    /**
     * Set when atext resumes the atom after such a comment. Whether that is an
     * error depends on what the token turns out to be: the local part of an
     * addr-spec (resolved at '@' → reject, RFC 5322 §3.2.3) or a display-name
     * phrase where "word CFWS word" is legal (resolved at '<' → clear).
     * @var bool
     */
    public $local_atom_split_by_comment = false;

    /** @var array<int, string> Extracted RFC 5322 comments. */
    public $comments = [];

    /**
     * True while the parser is inside angle-addr (between `<` and `>`).
     * Used to gate obs-route detection per RFC 5322 §4.4.
     * @var bool
     */
    public $in_angle_addr = false;

    /**
     * @var bool
     * True once `<` opened an angle-addr; unlike in_angle_addr, `>` keeps it.
     */
    public $had_angle_addr = false;

    /**
     * @var bool
     * True while the last local-part token is a '.', across CFWS (`"a". @b`).
     */
    public $local_after_dot = false;

    /**
     * @var bool
     * True just after a comment that followed a domain atom (`a@b(c)`).
     */
    public $comment_after_domain_atext = false;

    /**
     * @var bool
     * A display-name word was read, even an empty one (`""`).
     */
    public $name_has_word = false;

    /**
     * A bare CR or LF and a comment follow the name so far.
     *
     * @var bool
     */
    public $name_line_break = false;

    /**
     * @var bool
     * Some display-name word is quoted; name_quoted describes the last one.
     */
    public $name_has_quoted = false;

    /**
     * @var bool
     * A non-atext character was read outside quotes before '<' or '@'.
     */
    public $name_has_non_atext = false;

    /**
     * @var bool
     * Such a character was a control.
     */
    public $name_has_control = false;

    /**
     * @var array<int, int> Offsets of unquoted backslashes in name_parsed.
     */
    public $name_backslashes = [];

    /**
     * @var array<int, int> Offsets of unquoted backslashes in address_temp.
     */
    public $temp_backslashes = [];

    /**
     * @var array<int, true> Offsets in the pending word where a comment stood.
     */
    public $temp_gaps = [];

    /**
     * @var bool
     * Text directly follows a quoted word (`"a"b`): invalid once '@' confirms a local part.
     */
    public $atext_after_quote = false;

    /**
     * @var bool
     * The next character in a quoted-string is the target of a quoted-pair.
     */
    public $quote_escaped = false;

    /**
     * @var bool
     * Inside a domain literal of a source route.
     */
    public $route_in_literal = false;

    /**
     * Whether the source route reaches its end; null until a separator asks.
     *
     * @var ?bool
     */
    public $route_closes;

    /**
     * @var bool
     * Where skip-ahead stands: inside a quoted-string, comment or domain literal. Set by enterSkipAhead().
     */
    public $skip_quote = false;

    /**
     * @var bool
     */
    public $skip_literal = false;

    /**
     * @var int
     */
    public $skip_comment_level = 0;

    /**
     * @var bool
     */
    public $skip_escaped = false;

    /**
     * Accumulates the obs-route prefix (everything between `<` and the
     * terminating `:`) when ParseOptions::$allowObsRoute is true.
     * Empty string when no obs-route was seen.
     * @var string
     */
    public $obs_route = '';

    /**
     * @param int $state    Initial parser state (a Parse::STATE_* value).
     * @param int $subState Initial addr-spec sub-state (a Parse::STATE_* value).
     */
    public function __construct(int $state, int $subState)
    {
        // Requiring the initial states makes an un-initialized context
        // unrepresentable. The accumulator defaults are their reset values.
        $this->state = $state;
        $this->subState = $subState;
    }

    /**
     * Resets every accumulator field to its initial value, reusing the instance
     * for the next address in a multi-address parse (matches the historical
     * "rebuild the $emailAddress array" behaviour).
     *
     * @param int $state    Parser state to start the next address in (Parse::STATE_*).
     * @param int $subState Addr-spec sub-state to start it in (Parse::STATE_*).
     */
    public function resetAddress(int $state, int $subState): void
    {
        // Loop-control state, reset here so every per-address field has a single
        // source of truth. commentNestLevel in particular has no other reset:
        // leaving it out would let an unterminated comment leak into the next
        // address in a batch, self-healing only because '(' reassigns it to 1.
        $this->state = $state;
        $this->subState = $subState;
        $this->commentNestLevel = 0;

        $this->original_address = '';
        $this->name_parsed = '';
        $this->local_part_parsed = '';
        $this->domain = '';
        $this->domain_ascii = null;
        $this->ip = '';
        $this->invalid = false;
        $this->invalid_reason = null;
        $this->invalid_reason_code = null;
        $this->local_part_quoted = false;
        $this->name_quoted = false;
        $this->address_temp_quoted = false;
        $this->after_closing_quote = false;
        $this->atom_before_quote = false;
        $this->local_leading_dot = false;
        $this->local_mixed_words = false;
        $this->quote_temp = '';
        $this->address_temp = '';
        $this->address_temp_period = 0;
        $this->special_char_in_substate = null;
        $this->comment_temp = '';
        $this->comment_escaped = false;
        $this->comment_after_local_atext = false;
        $this->local_atom_split_by_comment = false;
        $this->comments = [];
        $this->in_angle_addr = false;
        $this->had_angle_addr = false;
        $this->local_after_dot = false;
        $this->comment_after_domain_atext = false;
        $this->name_has_word = false;
        $this->name_line_break = false;
        $this->name_has_quoted = false;
        $this->name_has_non_atext = false;
        $this->name_has_control = false;
        $this->name_backslashes = [];
        $this->temp_backslashes = [];
        $this->temp_gaps = [];
        $this->atext_after_quote = false;
        $this->quote_escaped = false;
        $this->route_in_literal = false;
        $this->route_closes = null;
        $this->obs_route = '';
    }

    /** Marks the address invalid. A later call replaces the reason. */
    public function fail(?string $reason, ?ParseErrorCode $code): void
    {
        $this->invalid = true;
        $this->invalid_reason = $reason;
        $this->invalid_reason_code = $code;
    }

    /** A closed quoted word is part of the local part being read (RFC 5322 §3.4.1). */
    public function flushQuoteToLocalPart(): void
    {
        if ($this->quote_temp !== '') {
            $this->local_part_parsed .= $this->quote_temp;
            $this->quote_temp = '';
            $this->local_part_quoted = true;
        }
    }

    /** A closed quoted word is followed by more text, which is a name or a local part. */
    public function flushQuoteToWord(): void
    {
        if ($this->quote_temp !== '') {
            $this->address_temp .= $this->quote_temp;
            $this->address_temp_quoted = true;
            $this->quote_temp = '';
        }
    }
}
