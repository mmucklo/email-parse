<?php

namespace Email;

use Email\ParseErrorCode as Err;
use Psr\Log\LoggerInterface;

/**
 * Class Parse.
 */
class Parse
{
    // Constants for the state-machine of the parser
    private const STATE_TRIM = 0;
    private const STATE_QUOTE = 1;
    private const STATE_ADDRESS = 2;
    private const STATE_COMMENT = 3;
    // 4 was STATE_NAME: never assigned (display names accumulate in STATE_START).
    private const STATE_LOCAL_PART = 5;
    private const STATE_DOMAIN = 6;
    private const STATE_AFTER_DOMAIN = 7;
    private const STATE_SQUARE_BRACKET = 8;
    private const STATE_SKIP_AHEAD = 9;
    private const STATE_END_ADDRESS = 10;
    private const STATE_START = 11;

    /**
     * RFC 5322 §4.4 obs-domain-list: "@" domain *("," [CFWS] ["@" domain]). A
     * domain is a dot-atom or literal; comments are matched without nesting.
     */
    private const OBS_DOMAIN_LIST = '/\A@(?<d>(?<w>(?:[ \t\r\n]|\([^()\\\\]*\))*+)(?:(?<a>[^\s@,:;<>()\[\]\\\\".]++)(?:\.(?&a))*+|\[[^\[\]\\\\]*\])(?&w))(?:,(?&w)(?:@(?&d))?)*+\z/';

    /** The full set of whitespace characters, as a lookup map (RFC 5234 WSP + CR/LF). */
    private const WHITESPACE = [' ' => true, "\t" => true, "\r" => true, "\n" => true];

    /**
     * Absorbs the obsolete source-route prefix inside angle-addr
     * (RFC 5322 §4.4 obs-route: `"<" obs-domain-list ":" addr-spec ">"`).
     * Consumes characters from the leading `@` up to the `:` terminator,
     * then resumes normal addr-spec parsing.
     */
    private const STATE_OBS_ROUTE = 12;

    /**
     * @var ?Parse
     */
    protected static $instance;

    /**
     * @var ?LoggerInterface
     */
    protected $logger;

    /**
     * @var ParseOptions
     */
    protected $options;

    /**
     * Lazily-created intl Spoofchecker, reused across a batch (see detectConfusableDomain).
     * @var ?\Spoofchecker
     */
    private $spoofchecker = null;

    /** @var array<class-string, true> Subclasses already checked for overrides of methods 4.0 seals. */
    private static $checkedSubclasses = [];

    /** >0 while a typed method routes through parse(), which then stays silent.
     * @var int */
    private $typedDepth = 0;

    /**
     * Allow Parse to be instantiated as a singleton.
     *
     * @deprecated 3.10 Use `new Parse($logger, $options)`. Removed in 5.0.
     *
     * @return Parse The instance
     */
    public static function getInstance(): Parse
    {
        trigger_deprecation('mmucklo/email-parse', '3.10', 'Parse::getInstance() is deprecated, use "new Parse($logger, $options)" instead. It is removed in 5.0.');

        if (!self::$instance) {
            return self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Constructor.
     *
     * @param LoggerInterface|null $logger  PSR-3 compliant logger
     * @param ParseOptions|null    $options Parser configuration options
     */
    public function __construct(
        ?LoggerInterface $logger = null,
        ?ParseOptions $options = null
    ) {
        $this->logger = $logger;
        $this->options = $options ?: new ParseOptions(['%', '!']);

        if (static::class !== self::class && !isset(self::$checkedSubclasses[static::class])) {
            self::$checkedSubclasses[static::class] = true;
            $this->reportSealedOverrides();
        }
    }

    /**
     * 4.0 makes validateLocalPart()/validateDomainName() private and stops routing
     * the typed methods through parse(), so an override silently stops taking
     * effect there. Report it once per subclass.
     */
    private function reportSealedOverrides(): void
    {
        $class = new \ReflectionClass($this);
        $sealed = [
            'parse' => 'Overriding %s::parse() is deprecated: in 4.0 parseSingle(), parseMultiple() and parseStream() no longer call it. Pre-process input before calling the parser, or wrap the typed result.',
            'validateLocalPart' => 'Overriding %s::validateLocalPart() is deprecated: it is private in 4.0 and overrides are no longer called. Configure validation through ParseOptions.',
            'validateDomainName' => 'Overriding %s::validateDomainName() is deprecated: it is private in 4.0 and overrides are no longer called. Configure validation through ParseOptions.',
        ];
        // An anonymous class name carries "\0<file>:<line>"; trigger_error() before
        // PHP 8.4 truncates its message at the NUL, losing the explanation.
        $name = strstr(static::class, "\0", true) ?: static::class;
        foreach ($sealed as $method => $message) {
            if ($class->getMethod($method)->getDeclaringClass()->getName() !== self::class) {
                trigger_deprecation('mmucklo/email-parse', '3.10', $message, $name);
            }
        }
    }

    /**
     * Allows for post-construct injection of a logger.
     *
     * In 4.0 this implements Psr\Log\LoggerAwareInterface and returns void:
     * do not chain on the return value.
     *
     * @param LoggerInterface $logger PSR-3 compliant logger
     */
    public function setLogger($logger): Parse
    {
        $this->logger = $logger;

        return $this;
    }

    /**
     * @deprecated 3.10 Pass options to the constructor; a parser's configuration
     *             should not change for the life of the instance. Removed in 5.0.
     * @param \Email\ParseOptions $options
     */
    public function setOptions($options): Parse
    {
        trigger_deprecation('mmucklo/email-parse', '3.10', 'Parse::setOptions() is deprecated, pass options to the constructor instead. It is removed in 5.0.');

        $this->options = $options;

        return $this;
    }

    /**
     * @return ParseOptions
     */
    public function getOptions(): ParseOptions
    {
        return $this->options;
    }

    /**
     * Abstraction to prevent logging when there's no logger.
     *
     * @param mixed  $level
     * @param string $message
     */
    protected function log($level, $message): void
    {
        ($nullsafeVariable1 = $this->logger) ? $nullsafeVariable1->log($level, $message) : null;
    }

    /**
     * Validates IP address with global range check.
     *
     * For PHP 8.2+, uses FILTER_FLAG_GLOBAL_RANGE constant.
     * For PHP 8.1, manually checks if IP is in global range.
     *
     * @param string $ip The IP address to validate
     * @param int $ipType FILTER_FLAG_IPV4 or FILTER_FLAG_IPV6
     * @return bool True if IP is valid and in global range, false otherwise
     */
    private function validateIpGlobalRange(string $ip, int $ipType): bool
    {
        // PHP 8.2+ exposes FILTER_FLAG_GLOBAL_RANGE. Look it up via constant() so
        // static analyzers running against a PHP 8.1 baseline do not flag it as
        // an undefined reference.
        if (defined('FILTER_FLAG_GLOBAL_RANGE')) {
            /** @var int $globalRangeFlag */
            $globalRangeFlag = constant('FILTER_FLAG_GLOBAL_RANGE');

            return filter_var($ip, FILTER_VALIDATE_IP, $ipType | $globalRangeFlag) !== false;
        }

        // PHP 8.1: Manually check for private/reserved ranges
        if (preg_match("/^::ffff:(\d+\.\d+.\d+.\d+)$/i", $ip, $matches)) {
            $ip = $matches[1];
            // FILTER_FLAG_NO_RES_RANGE does not cover all IETF-assigned special-purpose ranges.
            // Explicitly reject IETF Protocol Assignments (RFC 5736: 192.0.0.0/24) and
            // documentation TEST-NET ranges (RFC 5737: 192.0.2.0/24, 198.51.100.0/24, 203.0.113.0/24).
            if (strncmp($ip, "192.0.0.", strlen("192.0.0.")) === 0 || strncmp($ip, "192.0.2.", strlen("192.0.2.")) === 0 || strncmp($ip, "198.51.100.", strlen("198.51.100.")) === 0 || strncmp($ip, "203.0.113.", strlen("203.0.113.")) === 0) {
                return false;
            }
            $ipType = FILTER_FLAG_IPV4;
        }

        // 2001:db8::/32 is reserved for documentation (RFC 3849). Older PHP's
        // FILTER_FLAG_NO_RES_RANGE does not reject it for IPv6 (only 8.2+'s
        // FILTER_FLAG_GLOBAL_RANGE does), so check it explicitly for consistency
        // across the supported 7.1-8.1 range.
        if ($ipType === FILTER_FLAG_IPV6 && preg_match('/^2001:0?db8:/i', $ip)) {
            return false;
        }

        // Check if it's NOT in private or reserved ranges
        return filter_var($ip, FILTER_VALIDATE_IP, $ipType | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * Parse a single email address and return a typed value object.
     *
     * Recommended over {@see parse()} when you want IDE autocomplete and
     * static-analysis friendly access to the parsed fields.
     * @param string $email
     * @param string $encoding
     */
    public function parseSingle($email, $encoding = 'UTF-8'): ParsedEmailAddress
    {
        return ParsedEmailAddress::fromArray($this->parseTyped($email, false, $encoding));
    }

    /**
     * Parse a list of email addresses and return a typed result.
     *
     * Recommended over {@see parse()} in multi-address mode for the same reasons as
     * {@see parseSingle()}. Separator handling and per-address rules are configured
     * via {@see ParseOptions}.
     * @param string $emails
     * @param string $encoding
     */
    public function parseMultiple($emails, $encoding = 'UTF-8'): ParseResult
    {
        /** @var array{success: bool, reason: ?string, email_addresses: array<int, array<string, mixed>>} $raw */
        $raw = $this->parseTyped($emails, true, $encoding);

        return ParseResult::fromArray($raw);
    }

    /**
     * Lazily parse a batch of email address strings, yielding one
     * {@see ParsedEmailAddress} per matched address.
     *
     * Use this when processing large batches (e.g. a CSV of mailing-list
     * addresses) where holding every parsed result in memory is undesirable.
     * Each item in `$input` is parsed with multi-address separator handling,
     * so a single item may contain several comma- or whitespace-separated
     * addresses.
     *
     *   foreach ($parser->parseStream($csvRows) as $addr) {
     *       if ($addr->invalid) continue;
     *       $repo->upsert($addr->simpleAddress);
     *   }
     *
     * @param  iterable<string> $input    Each item is an address string (optionally multi-address).
     * @param  string           $encoding Character encoding of the input strings.
     * @return \Generator<ParsedEmailAddress>
     */
    public function parseStream($input, $encoding = 'UTF-8'): \Generator
    {
        foreach ($input as $emails) {
            $result = $this->parseTyped((string) $emails, true, $encoding);
            foreach ($result['email_addresses'] as $address) {
                yield ParsedEmailAddress::fromArray($address);
            }
        }
    }

    /**
     * The typed methods still dispatch through parse() in 3.x (so a subclass
     * override keeps applying); the depth counter keeps that internal call from
     * raising parse()'s own deprecation notice.
     *
     * @return array<string, mixed>
     */
    private function parseTyped(string $emails, bool $multiple, string $encoding): array
    {
        ++$this->typedDepth;

        try {
            return $this->parse($emails, $multiple, $encoding);
        } finally {
            --$this->typedDepth;
        }
    }

    /**
     * Parses a list of 1 to n email addresses separated by space or comma.
     *
     * Compliance level is controlled by the ParseOptions passed to the constructor:
     *   - ParseOptions::rfc5321()  — RFC 5321 Mailbox (strict ASCII, SMTP-compatible)
     *   - ParseOptions::rfc6531()  — RFC 6531/6532 (full UTF-8, NFC normalization)
     *   - ParseOptions::rfc5322()  — RFC 5322 addr-spec with obs-local-part (recommended default)
     *   - ParseOptions::rfc2822()  — RFC 2822 maximum compatibility
     *   - new ParseOptions()       — Legacy v2.x behavior
     *
     * Quoted strings in the middle of an address (e.g. test"test"test@xyz.com)
     * are tolerated by the parser but obs-local-part is only accepted when
     * ParseOptions::$allowObsLocalPart is true (RFC 5322 §4.4).
     * Backslash-escaping outside of quotes (test\@test@xyz.com) is not supported;
     * write it as "test\@test"@xyz.com instead (RFC 5322 §3.2.4).
     *
     * Here are a few other examples:
     *
     *  "John Q. Public" <johnpublic@xyz.com>
     *  this.is.an.address@xyz.com
     *  how-about-an-ip@[8.8.8.8]
     *  how-about-comments(this is a comment!!)@xyz.com
     *
     * @deprecated 3.10 Use parseSingle(), parseMultiple() or parseStream(); call
     *             ->toArray() on the result for this array shape. Removed in 5.0.
     *
     * @param string $emails   List of email addresses separated by comma or space if multiple
     * @param bool   $multiple (optional, default: true) Whether to parse for multiple email addresses or not
     * @param string $encoding (optional, default: 'UTF-8') Character encoding of the $emails input string
     *
     * @return array if ($multiple):
     *               array('success' => boolean, // true only if all addresses are valid
     *               'reason' => string|null, // failure summary if any address is invalid, null otherwise
     *               'email_addresses' =>
     *               array('address' => string, // canonical address, comments stripped
     *               'original_address' => string, // raw address as given, comments included
     *               'simple_address' => string, // local-part@domain-part (e.g. someone@somewhere.com)
     *               'name' => string, // display name including quotes (e.g.: "John Q. Public")
     *               'name_parsed' => string, // display name without quotes (e.g.: John Q. Public)
     *               'local_part' => string, // local-part including quotes if quoted (e.g. "john")
     *               'local_part_parsed' => string, // local-part without quotes (e.g. john)
     *               'domain' => string, // domain after '@' (may be Unicode/U-label)
     *               'domain_ascii' => string|null, // punycode A-label domain when includeDomainAscii=true
     *               'ip' => string, // IP address if domain-literal used (e.g. 8.8.8.8)
     *               'domain_part' => string, // domain or [IP] as it appears after '@'
     *               'invalid' => boolean, // true if the address failed validation
     *               'invalid_reason' => string|null, // reason for failure, null if valid
     *               'invalid_reason_code' => ParseErrorCode|null, // structured error code, null if valid
     *               'comments' => array), // extracted RFC 5322 comments (e.g. ['note'])
     *               array( .... ) // the next email address matched
     *               )
     *               else:
     *               array('address' => string, 'original_address' => string,
     *               'simple_address' => string, 'name' => string, 'name_parsed' => string,
     *               'local_part' => string, 'local_part_parsed' => string,
     *               'domain' => string, 'domain_ascii' => string|null,
     *               'ip' => string, 'domain_part' => string,
     *               'invalid' => boolean, 'invalid_reason' => string|null,
     *               'invalid_reason_code' => ParseErrorCode|null, 'comments' => array)
     *               endif;
     */
    public function parse($emails, $multiple = true, $encoding = 'UTF-8'): array
    {
        if ($this->typedDepth === 0) {
            trigger_deprecation('mmucklo/email-parse', '3.10', 'Parse::parse() is deprecated, use parseSingle(), parseMultiple() or parseStream() instead (->toArray() returns the same array). It is removed in 5.0.');
        }

        $emailAddresses = [];

        // Per-parse accumulator. A fresh instance (never an instance property)
        // keeps parse() reentrant across a localPartNormalizer callback. The
        // constructor requires the initial state (STATE_TRIM) and sub-state
        // (STATE_START, for when we reach the xyz@somewhere.com address itself),
        // so the context is fully initialized before its first use.
        $ctx = new ParseContext(self::STATE_TRIM, self::STATE_START);

        $success = true;
        $reason = null;

        // Split once into an array of characters rather than calling
        // mb_substr($emails, $i, 1) on every iteration. For multi-byte encodings
        // each mb_substr rescans from the start of the string (O(n) per call, so
        // O(n^2) over the loop); mb_str_split does it in a single O(n) pass.
        if ($encoding === 'UTF-8' && preg_match('//u', $emails) === false) {
            // Invalid UTF-8: native mb_str_split (7.4+) returns byte-preserving
            // single "characters", but symfony/polyfill-mbstring (PHP < 7.4)
            // returns false. Split explicitly — into UTF-8 sequences, keeping any
            // lone/invalid byte as its own character — so malformed input parses
            // identically across PHP versions.
            preg_match_all('/[\x00-\x7F]|[\xC0-\xFF][\x80-\xBF]*|./s', $emails, $splitMatches);
            $chars = $splitMatches[0];
        } else {
            $chars = mb_str_split($emails, 1, $encoding);
        }
        $len = count($chars);
        if (0 == $len) {
            $success = false;
            $reason = 'No emails passed in';
        }
        // Whitespace treated as insignificant (folding/separators; trimmable). In
        // single-address mode CR and LF are excluded — a lone addr-spec has no line
        // endings — unless trimSingleAddressWhitespace opts back into liberal trimming.
        $allowedWhitespace = $this->options->getAllowedWhitespace();
        if (!$multiple && !$this->options->trimSingleAddressWhitespace) {
            unset($allowedWhitespace["\r"], $allowedWhitespace["\n"]);
        }

        // Publish the input snapshot and hoisted config onto the context so the
        // per-state handlers can read them without long parameter lists. $chars
        // and $len are also kept as locals below for the tight loop counter.
        $ctx->chars = $chars;
        $ctx->len = $len;
        $ctx->multiple = $multiple;
        $ctx->emails = $emails;
        $ctx->separators = $this->options->getSeparators();
        $ctx->bannedChars = $this->options->getBannedChars();
        $ctx->useWhitespaceAsSeparator = $this->options->getUseWhitespaceAsSeparator();
        $ctx->allowedWhitespace = $allowedWhitespace;

        $curChar = null;
        for ($i = 0; $i < $len; ++$i) {
            $prevChar = $curChar; // Previous Character
            $curChar = $chars[$i]; // Current Character
            switch ($ctx->state) {
                case self::STATE_SKIP_AHEAD:
                    $this->handleStateSkipAhead($ctx, $curChar);

                    break;
                    /* @noinspection PhpMissingBreakStatementInspection — STATE_TRIM falls through to STATE_ADDRESS */
                case self::STATE_TRIM:
                    if (!$this->handleStateTrim($ctx, $curChar)) {
                        break;
                    }
                    // no break — a plain character falls through to STATE_ADDRESS
                case self::STATE_ADDRESS:
                    $this->handleStateAddress($ctx, $curChar, $prevChar, $i);

                    break;
                case self::STATE_SQUARE_BRACKET:
                    $this->handleStateSquareBracket($ctx, $curChar);

                    break;
                case self::STATE_OBS_ROUTE:
                    $this->handleStateObsRoute($ctx, $curChar);

                    break;
                case self::STATE_QUOTE:
                    $this->handleStateQuote($ctx, $curChar, $i);

                    break;
                case self::STATE_COMMENT:
                    $this->handleStateComment($ctx, $curChar);

                    break;
                default:
                    // Shouldn't ever get here - what is $ctx->state?
                    $ctx->original_address .= $curChar;
                    $ctx->invalid = true;
                    $ctx->invalid_reason = 'Error during parsing';
                    $ctx->invalid_reason_code = Err::ParseError();
                    $this->log('error', "Email\\Parse->parse - error during parsing - \$state: {$ctx->state}\n\$subState: {$ctx->subState}\n\$i: {$i}\n\$curChar: {$curChar}");

                    break;
            }

            // if there's a $ctx->original_address and the state is set to STATE_END_ADDRESS
            if (self::STATE_END_ADDRESS == $ctx->state && strlen($ctx->original_address) > 0) {
                $invalid = $this->addAddress(
                    $emailAddresses,
                    $ctx,
                    $i
                );

                if ($invalid) {
                    if (!$success) {
                        $reason = 'Invalid email addresses';
                    } else {
                        $reason = 'Invalid email address';
                        $success = false;
                    }
                }

                // Reset all per-address state before the next address in the batch.
                $ctx->resetAddress(self::STATE_TRIM, self::STATE_START);
            }

            // Fire once, on the transition into invalid: STATE_SKIP_AHEAD does not clear
            // the flag, so without the state guard this block would re-run every remaining
            // character — and interpolating the full $emails / original_address each time
            // (even under a NullLogger, the argument is still built) makes malformed input
            // O(n^2). See the DoS regression benchmark.
            if ($ctx->invalid && self::STATE_SKIP_AHEAD !== $ctx->state) {
                $this->log('debug', "Email\\Parse->parse - invalid - {$ctx->invalid_reason}\n\$ctx->original_address {$ctx->original_address}\n\$emails: {$emails}");
                $ctx->state = self::STATE_SKIP_AHEAD;
            }
        }

        // End-of-input reached still inside a delimiter (quote, comment, domain
        // literal, or obs-route) — the construct was never closed. Keyed on the
        // parser state rather than quote_temp, since bracket/comment content is
        // buffered elsewhere (a closed delimiter always returns to STATE_ADDRESS).
        if (!$ctx->invalid && in_array($ctx->state, [self::STATE_QUOTE, self::STATE_COMMENT, self::STATE_SQUARE_BRACKET, self::STATE_OBS_ROUTE], true)) {
            $ctx->invalid = true;
            switch ($ctx->state) {
                case self::STATE_QUOTE:
                    [$ctx->invalid_reason, $ctx->invalid_reason_code] = ['No ending quote: \'"\'', Err::UnterminatedQuote()];

                    break;
                case self::STATE_COMMENT:
                    [$ctx->invalid_reason, $ctx->invalid_reason_code] = ['No closing parenthesis: \')\'', Err::UnterminatedComment()];

                    break;
                case self::STATE_SQUARE_BRACKET:
                    [$ctx->invalid_reason, $ctx->invalid_reason_code] = ['No closing square bracket: \']\'', Err::UnterminatedSquareBracket()];

                    break;
                case self::STATE_OBS_ROUTE:
                    [$ctx->invalid_reason, $ctx->invalid_reason_code] = ['Incomplete obs-route: missing colon before end of input', Err::IncompleteAddress()];

                    break;
            }
        }
        if (!$ctx->invalid && ($ctx->address_temp !== '' || $ctx->quote_temp !== '')) {
            $this->log('error', "Email\\Parse->parse - corruption during parsing - leftovers:\n\$i: {$i}\n\$ctx->address_temp: {$ctx->address_temp}\n\$ctx->quote_temp: {$ctx->quote_temp}\nEmails: {$emails}");
            $ctx->invalid = true;
            $ctx->invalid_reason = 'Incomplete address';
            $ctx->invalid_reason_code = Err::IncompleteAddress();
            if (!$success) {
                $reason = 'Invalid email addresses';
            } else {
                $reason = 'Invalid email address';
                $success = false;
            }
        }

        // Did we find no email addresses at all? An empty local-part only counts as
        // "no address" when it is unquoted; `""@domain` is a legitimately-empty quoted
        // local-part whose acceptance is decided later by rejectEmptyQuotedLocalPart.
        if (!$ctx->invalid && !count($emailAddresses) && ($ctx->original_address === '' || ($ctx->local_part_parsed === '' && !$ctx->local_part_quoted))) {
            $success = false;
            $reason = 'No email addresses found';
            if (!$multiple) {
                $ctx->invalid = true;
                $ctx->invalid_reason = 'No email address found';
                $ctx->invalid_reason_code = Err::IncompleteAddress();
                $this->addAddress(
                    $emailAddresses,
                    $ctx,
                    $i
                );
            }
        } elseif ($ctx->original_address !== '') {
            $invalid = $this->addAddress(
                $emailAddresses,
                $ctx,
                $i
            );
            if ($invalid) {
                if (!$success) {
                    $reason = 'Invalid email addresses';
                } else {
                    $reason = 'Invalid email address';
                    $success = false;
                }
            }
        }
        if ($multiple) {
            return ['success' => $success, 'reason' => $reason, 'email_addresses' => $emailAddresses];
        } else {
            return $emailAddresses[0];
        }
    }

    /**
     * STATE_SKIP_AHEAD: a bad address was seen; discard characters until the next
     * separator, then let the main loop transition to STATE_END_ADDRESS.
     */
    private function handleStateSkipAhead(ParseContext $ctx, string $curChar): void
    {
        $isWhitespaceSeparator = $ctx->useWhitespaceAsSeparator && isset($ctx->allowedWhitespace[$curChar]);

        if ($ctx->multiple && ($isWhitespaceSeparator || isset($ctx->separators[$curChar]))) {
            $ctx->state = self::STATE_END_ADDRESS;
        } else {
            $ctx->original_address .= $curChar;
        }
    }

    /**
     * STATE_TRIM: skip leading whitespace and detect a leading quote/comment.
     *
     * @return bool true when the character is ordinary and parsing should fall
     *              through to STATE_ADDRESS; false when it was consumed here
     */
    private function handleStateTrim(ParseContext $ctx, string $curChar): bool
    {
        if (isset($ctx->allowedWhitespace[$curChar])) {
            return false;
        }
        $ctx->state = self::STATE_ADDRESS;
        if ('"' == $curChar) {
            $ctx->original_address .= $curChar;
            $ctx->state = self::STATE_QUOTE;

            return false;
        }
        if ('(' == $curChar) {
            $ctx->original_address .= $curChar;
            $ctx->state = self::STATE_COMMENT;
            // A leading comment opens at nest level 1 (matches the
            // STATE_ADDRESS entry); without this an unbalanced nested
            // comment like "((x)" would appear closed after one ")".
            $ctx->commentNestLevel = 1;

            return false;
        }

        // Non-whitespace, non-special char: fall through to STATE_ADDRESS processing.
        return true;
    }

    /**
     * STATE_ADDRESS: the main dispatch on the current character. Small structural
     * branches are handled inline; the heavier ones (CFWS, '@', '.', atext and
     * non-atext runs) delegate to dedicated helpers below.
     */
    private function handleStateAddress(ParseContext $ctx, string $curChar, ?string $prevChar, int $i): void
    {
        if (!isset($ctx->separators[$curChar]) || !$ctx->multiple) {
            $ctx->original_address .= $curChar;
        }

        if ($ctx->after_closing_quote) {
            $ctx->after_closing_quote = false;
            // RFC 5322 §3.2.4: a quoted-string is a whole word. Only a dot
            // (obs word.word), '@', angle brackets, CFWS, or a separator may
            // follow it — atext or a second quote directly abutting it is invalid.
            if ('"' === $curChar || $curChar > "\x7f" || preg_match('/[A-Za-z0-9_\-!#$%&\'*+\/=?^`{|}~]/', $curChar)) {
                $ctx->invalid = true;
                $ctx->invalid_reason = 'A quoted string in the local part must be followed by a dot, "@", or the end — text or a second quote cannot immediately follow it';
                $ctx->invalid_reason_code = Err::AtextAfterQuotedString();
            }
        }

        if ($ctx->comment_after_local_atext) {
            $ctx->comment_after_local_atext = false;
            // atext or a second quoted-string resuming the word after a comment.
            // Defer the verdict: it is only an error if this turns out to be an
            // addr-spec local part (resolved at '@'); in a display-name phrase
            // "word CFWS word" is legal and is cleared at '<'.
            if ('"' === $curChar || $curChar > "\x7f" || preg_match('/[A-Za-z0-9_\-!#$%&\'*+\/=?^`{|}~]/', $curChar)) {
                $ctx->local_atom_split_by_comment = true;
            }
        }

        if ($ctx->comment_after_domain_atext) {
            $ctx->comment_after_domain_atext = false;
            // RFC 5322 §3.2.3: CFWS surrounds an atom, never splits it. Joining the
            // halves would name another domain (`a@goo(c)gle.com`).
            if ($curChar > "\x7f" || preg_match('/[A-Za-z0-9_\-!#$%&\'*+\/=?^`{|}~]/', $curChar)) {
                $ctx->invalid = true;
                $ctx->invalid_reason = 'A comment cannot appear between characters of a domain label';
                $ctx->invalid_reason_code = Err::AtextAfterComment();
            }
        }

        if ('(' == $curChar) {
            // Handle comment
            $ctx->state = self::STATE_COMMENT;
            $ctx->commentNestLevel = 1;

            return;
        } elseif (isset($ctx->separators[$curChar])) {
            // Handle separator (comma, semicolon, etc.)
            if ($ctx->multiple && (self::STATE_DOMAIN == $ctx->subState || self::STATE_AFTER_DOMAIN == $ctx->subState)) {
                // If we're already in the domain part, this should be the end of the address
                $ctx->state = self::STATE_END_ADDRESS;

                return;
            } else {
                $ctx->invalid = true;
                if ($ctx->multiple || ($i + 5) >= $ctx->len) {
                    $ctx->invalid_reason = 'Misplaced separator or missing "@" symbol';
                    $ctx->invalid_reason_code = Err::MisplacedSeparator();
                } else {
                    $ctx->invalid_reason = 'Separator not permitted - only one email address allowed';
                    $ctx->invalid_reason_code = Err::SeparatorNotPermitted();
                }
            }
        } elseif (isset($ctx->allowedWhitespace[$curChar])) {
            if ($this->handleAddressWhitespace($ctx, $curChar, $i)) {
                return;
            }
        } elseif ('<' == $curChar) {
            // Start of the local part
            // After the domain an angle-addr cannot reopen (`a@[1.2.3.4]<b@x>`).
            if (self::STATE_LOCAL_PART == $ctx->subState || self::STATE_DOMAIN == $ctx->subState
                || self::STATE_AFTER_DOMAIN == $ctx->subState) {
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Email address contains multiple opening "<" (either a typo or multiple emails that need to be separated by a comma or space)';
                $ctx->invalid_reason_code = Err::MultipleOpeningAngle();
            } else {
                // Here should be the start of the local part for sure everything else then is part of the name
                $ctx->subState = self::STATE_LOCAL_PART;
                $ctx->special_char_in_substate = null;
                $ctx->in_angle_addr = true;
                $ctx->had_angle_addr = true;
                // Any quote before `<` was the display name, not the local part;
                // clear the quoted flag the closing-quote handler set so the real
                // local-part inside the angle-addr starts unquoted. Likewise any
                // comment before `<` sat in the display-name phrase (legal there),
                // not an addr-spec local part — clear the deferred split marker.
                $ctx->local_part_quoted = false;
                $ctx->local_atom_split_by_comment = false;
                $this->handleQuote($ctx);
            }
        } elseif ('>' == $curChar) {
            // Should be the end of the domain part. Accept STATE_DOMAIN
            // (normal dot-atom domain) and also STATE_AFTER_DOMAIN, which a
            // domain-literal (`<user@[1.2.3.4]>`, `]` transitions to AFTER_DOMAIN)
            // or trailing CFWS reaches — but only when a domain or IP is actually
            // present, so `<user@ >` / `<user@[]>` still fail.
            if (!$ctx->in_angle_addr) {
                // RFC 5322 §3.4: '>' only closes an angle-addr.
                $ctx->invalid = true;
                $ctx->invalid_reason = "Closing '>' without an opening '<'";
                $ctx->invalid_reason_code = Err::UnmatchedClosingAngle();
            } elseif (self::STATE_DOMAIN == $ctx->subState
                || (self::STATE_AFTER_DOMAIN == $ctx->subState
                    && ('' !== $ctx->domain || '' !== $ctx->ip))) {
                $ctx->subState = self::STATE_AFTER_DOMAIN;
                $ctx->in_angle_addr = false;
            } else {
                $ctx->invalid = true;
                $ctx->invalid_reason = "Did not find domain name before a closing '>'";
                $ctx->invalid_reason_code = Err::MissingDomainBeforeClosingAngle();
            }
        } elseif ('"' == $curChar) {
            // If we hit a quote - change to the quote state, unless it's in the domain, in which case it's error
            if (self::STATE_DOMAIN == $ctx->subState || self::STATE_AFTER_DOMAIN == $ctx->subState) {
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Quote \'"\' found where it shouldn\'t be';
                $ctx->invalid_reason_code = Err::MisplacedQuote();
            } else {
                $pending = self::STATE_LOCAL_PART == $ctx->subState ? $ctx->local_part_parsed : $ctx->address_temp;
                if ($pending !== '' && substr_compare($pending, '.', -strlen('.')) !== 0) {
                    $ctx->atom_before_quote = true;
                } elseif ($pending !== '') {
                    $ctx->local_mixed_words = true;
                }
                $ctx->local_after_dot = false;
                $ctx->state = self::STATE_QUOTE;
            }
        } elseif ('@' == $curChar) {
            $this->handleAddressAt($ctx);
        } elseif ('[' == $curChar) {
            // A domain literal ("[...]") is the entire domain (RFC 5322 §3.4.1),
            // so '[' is only valid at the start of the domain — not in the local
            // part, and not after domain characters or a first literal. Accepting
            // it mid-domain used to set both domain and ip and surface as an
            // internal "parser confusion" error.
            if (self::STATE_DOMAIN != $ctx->subState) {
                $ctx->invalid = true;
                $ctx->invalid_reason = "Invalid character '[' in email address";
                $ctx->invalid_reason_code = Err::InvalidOpeningBracket();
            } elseif ('' !== $ctx->domain || '' !== $ctx->ip) {
                $ctx->invalid = true;
                $ctx->invalid_reason = "A domain literal '[...]' must be the entire domain, not combined with other domain characters";
                $ctx->invalid_reason_code = Err::InvalidOpeningBracket();
            } else {
                $ctx->state = self::STATE_SQUARE_BRACKET;
            }
        } elseif ('.' == $curChar) {
            // Period placement (RFC 5322 §3.4) — inlined as it is per-character hot.
            if (('.' == $prevChar || $ctx->local_after_dot) && !$this->options->allowObsLocalPart) {
                // Consecutive dots only allowed when obs-local-part is enabled
                $ctx->invalid = true;
                $ctx->invalid_reason = "Email address should not contain two dots '.' in a row";
                $ctx->invalid_reason_code = Err::ConsecutiveDots();
            } elseif (self::STATE_LOCAL_PART == $ctx->subState) {
                // Flush a just-closed quoted word first ("x".y): the dot follows it.
                if ($ctx->quote_temp !== '') {
                    $ctx->local_part_parsed .= $ctx->quote_temp;
                    $ctx->quote_temp = '';
                    $ctx->local_part_quoted = true;
                }
                if ($ctx->local_part_quoted) {
                    $ctx->local_mixed_words = true;
                }
                if ($ctx->local_part_parsed === '' && !$ctx->local_part_quoted && !$this->options->allowObsLocalPart) {
                    // Leading dots only allowed when obs-local-part is enabled
                    $ctx->invalid = true;
                    $ctx->invalid_reason = "Email address can not start with '.'";
                    $ctx->invalid_reason_code = Err::LeadingDot();
                } else {
                    $ctx->local_part_parsed .= $curChar;
                    $ctx->local_after_dot = true;
                }
            } elseif (self::STATE_DOMAIN == $ctx->subState) {
                $ctx->domain .= $curChar;
            } elseif (self::STATE_AFTER_DOMAIN == $ctx->subState) {
                $ctx->invalid = true;
                $ctx->invalid_reason = "Stray period '.' found after domain of email address";
                $ctx->invalid_reason_code = Err::StrayPeriodAfterDomain();
            } elseif (self::STATE_START == $ctx->subState) {
                if ($ctx->address_temp === '' && $ctx->quote_temp === '') {
                    $ctx->local_leading_dot = true;
                }
                if ($ctx->quote_temp !== '') {
                    $ctx->address_temp .= $ctx->quote_temp;
                    $ctx->address_temp_quoted = true;
                    $ctx->quote_temp = '';
                }
                if ($ctx->address_temp_quoted) {
                    $ctx->local_mixed_words = true;
                }
                $ctx->address_temp .= $curChar;
                $ctx->local_after_dot = true;
                ++$ctx->address_temp_period;
            } else {
                // RFC 5322 §3.4: a period is not an atext character and is not
                // valid in an unquoted display name or at the start of an address.
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Stray period found in email address.  If the period is part of a person\'s name, it must appear in double quotes - e.g. "John Q. Public". Otherwise, an email address shouldn\'t begin with a period.';
                $ctx->invalid_reason_code = Err::StrayPeriod();
            }
        } elseif (preg_match('/[A-Za-z0-9_\-!#$%&\'*+\/=?^`{|}~]/', $curChar)) {
            $ctx->local_after_dot = false;
            // atext (RFC 5322 §3.2.3) — the per-character hot path; inlined to keep
            // one call per character. Appends to the local-part, display name,
            // domain or pending word per the sub-state.
            if (isset($ctx->bannedChars[$curChar])) {
                $ctx->invalid = true;
                $ctx->invalid_reason = "This character is not allowed in email addresses submitted (please put in quotes if needed): '{$curChar}'";
                $ctx->invalid_reason_code = Err::CharacterNotAllowed();
            } elseif (('/' == $curChar || '|' == $curChar) &&
            $ctx->local_part_parsed === '' && $ctx->address_temp === '' && $ctx->quote_temp === '' && $ctx->name_parsed === '') {
                $ctx->invalid = true;
                $ctx->invalid_reason = "This character is not allowed at the beginning of an email address (please put in quotes if needed): '{$curChar}'";
                $ctx->invalid_reason_code = Err::InvalidCharacterAtStart();
            } elseif (self::STATE_LOCAL_PART == $ctx->subState) {
                // Legitimate character - Determine where to append based on the current 'substate'

                if ($ctx->quote_temp !== '') {
                    $ctx->local_part_parsed .= $ctx->quote_temp;
                    $ctx->quote_temp = '';
                    $ctx->local_part_quoted = true;
                }
                $ctx->local_part_parsed .= $curChar;
            } elseif (self::STATE_DOMAIN == $ctx->subState) {
                $ctx->domain .= $curChar;
            } else {
                if ($ctx->quote_temp !== '') {
                    $ctx->address_temp .= $ctx->quote_temp;
                    $ctx->address_temp_quoted = true;
                    $ctx->quote_temp = '';
                }
                $ctx->address_temp .= $curChar;
            }
        } else {
            $this->handleAddressNonAtext($ctx, $curChar);
        }
    }

    /**
     * STATE_ADDRESS whitespace (RFC 5322 §3.2.2 CFWS). Looks ahead past the WSP
     * run to classify the fold and decide whether it is absorbed, ends the
     * address, or is an error.
     *
     * @return bool true when the address is complete and the caller should stop
     *              processing this character (STATE_END_ADDRESS was set)
     */
    private function handleAddressWhitespace(ParseContext $ctx, string $curChar, int $i): bool
    {
        // Look ahead past the WSP run to find the next significant character; that
        // character determines which kind of CFWS this is and whether it can be
        // silently absorbed or if it marks an end-of-address / error.
        $foundComment = false;
        $lookAheadChar = null;
        for ($j = ($i + 1); $j < $ctx->len; ++$j) {
            $c = $ctx->chars[$j];
            if ('(' === $c) {
                $foundComment = true;

                break;
            }
            if (' ' !== $c && "\t" !== $c && "\r" !== $c && "\n" !== $c) {
                $lookAheadChar = $c;

                break;
            }
        }

        // CFWS absorption: whitespace is legal per RFC 5322 §3.2.3 at
        // dot-atom boundaries ("[CFWS] dot-atom-text [CFWS]") and per
        // §4.4 obs-angle-addr around the angle brackets. Detect the
        // position from subState + lookahead rather than emitting a
        // WhitespaceInAddress error. In multi-address mode with
        // strictMultiWhitespace, this obsolete internal folding is instead
        // rejected per-address (whitespace still separates addresses).
        $cfwsAbsorbed = false;
        if (!$foundComment && $lookAheadChar !== null && !($ctx->multiple && $this->options->strictMultiWhitespace)) {
            if (self::STATE_LOCAL_PART === $ctx->subState) {
                if ('@' === $lookAheadChar) {
                    // Trailing CFWS of the local-part dot-atom: "local @domain".
                    $cfwsAbsorbed = true;
                } elseif (
                    $ctx->in_angle_addr
                    && $ctx->local_part_parsed === ''
                    && $ctx->address_temp === ''
                    && $ctx->quote_temp === ''
                    && !$ctx->local_part_quoted
                ) {
                    // Leading CFWS inside angle-addr: "<  local@domain>".
                    $cfwsAbsorbed = true;
                }
            } elseif (self::STATE_DOMAIN === $ctx->subState || self::STATE_AFTER_DOMAIN === $ctx->subState) {
                if (self::STATE_DOMAIN === $ctx->subState && $ctx->domain === '' && $ctx->ip === '') {
                    // Leading CFWS of the domain dot-atom: "local@ domain".
                    $cfwsAbsorbed = true;
                } elseif ($ctx->in_angle_addr) {
                    // Trailing CFWS inside angle-addr: "<local@domain  >". The address
                    // ends at '>', not here.
                    $ctx->subState = self::STATE_AFTER_DOMAIN;
                    $cfwsAbsorbed = true;
                }
            } elseif (
                self::STATE_START === $ctx->subState
                && '@' === $lookAheadChar
                && ($ctx->address_temp !== '' || $ctx->local_part_quoted)
            ) {
                // Top-level addr-spec with no angle-addr: "local @domain".
                // The accumulated address_temp (or the quoted-string just
                // closed, `"a" @domain`) IS the local-part; absorb the
                // whitespace as trailing CFWS before the `@`.
                $cfwsAbsorbed = true;
            }
        }

        if ($cfwsAbsorbed) {
            // Silently skip the whitespace character; state unchanged.
        } elseif ($foundComment) {
            if (self::STATE_DOMAIN == $ctx->subState && $ctx->domain === '' && $ctx->ip === ''
                && !($ctx->multiple && $this->options->strictMultiWhitespace)) {
                // Leading CFWS of the domain: "local@ (comment)domain".
            } elseif (self::STATE_DOMAIN == $ctx->subState) {
                $ctx->subState = self::STATE_AFTER_DOMAIN;
            } elseif (self::STATE_LOCAL_PART == $ctx->subState && $ctx->multiple && $this->options->strictMultiWhitespace) {
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Email address contains whitespace';
                $ctx->invalid_reason_code = Err::WhitespaceInAddress();
            }
            // Otherwise CFWS next to a local-part word (`<a (c)@b>`); the comment
            // handler flags text that resumes the word after it.
        } elseif (
            $ctx->in_angle_addr
            && self::STATE_DOMAIN == $ctx->subState
            && $lookAheadChar === '>'
        ) {
            // Trailing CFWS inside angle-addr before `>`: "<local@domain >".
            // Absorb and transition as if we saw `>` next.
            $ctx->subState = self::STATE_AFTER_DOMAIN;
        } elseif (
            $ctx->multiple
            && $lookAheadChar !== null
            && isset($ctx->separators[$lookAheadChar])
            && (self::STATE_DOMAIN == $ctx->subState || self::STATE_AFTER_DOMAIN == $ctx->subState)
        ) {
            // Whitespace between the domain and a following separator
            // ("a@b.com , c@d.com"): absorb it and let the separator terminate
            // the address, rather than ending here and leaving the separator to
            // open an empty next address (a "misplaced separator" error).
            $ctx->subState = self::STATE_AFTER_DOMAIN;
        } elseif ($ctx->useWhitespaceAsSeparator &&
                  (self::STATE_DOMAIN == $ctx->subState || self::STATE_AFTER_DOMAIN == $ctx->subState)) {
            // Already past `@` and whitespace-as-separator: end address.
            // Single mode has no next address to separate; if the trailing
            // whitespace run contains a whitespace char excluded from the
            // effective set (e.g. CR/LF in strict single mode), that is
            // invalid trailing content — a dangling fold — not a terminator.
            if (!$ctx->multiple) {
                for ($k = $i; $k < $ctx->len && isset(self::WHITESPACE[$ctx->chars[$k]]); ++$k) {
                    if (!isset($ctx->allowedWhitespace[$ctx->chars[$k]])) {
                        $ctx->invalid = true;
                        $ctx->invalid_reason = 'Disallowed whitespace after address';
                        $ctx->invalid_reason_code = Err::WhitespaceInAddress();

                        break;
                    }
                }
            }
            $ctx->state = self::STATE_END_ADDRESS;

            return true;
        } else {
            if (self::STATE_LOCAL_PART == $ctx->subState) {
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Email address contains whitespace';
                $ctx->invalid_reason_code = Err::WhitespaceInAddress();
            } else {
                // Display-name phrase: absorb into name_parsed. `""` leaves no
                // text behind, so record it.
                if ($ctx->local_part_quoted && $ctx->quote_temp === '' && $ctx->address_temp === '') {
                    $ctx->name_empty_quoted = true;
                }
                $this->handleQuote($ctx);
                $ctx->name_parsed .= $curChar;
            }
        }

        return false;
    }

    /**
     * STATE_ADDRESS '@' handling: reject a misplaced '@', start an obs-route, or
     * flush the accumulated word(s) into the local-part and enter the domain.
     */
    private function handleAddressAt(ParseContext $ctx): void
    {
        // Dot placement for an unquoted local part is checked by validateLocalPart();
        // once a quoted word is involved the local part is validated as quoted, so
        // the word structure (word *("." word), RFC 5322 §3.4.1) is enforced here.
        $hasQuotedWord = $ctx->quote_temp !== '' || $ctx->address_temp_quoted || $ctx->local_part_quoted;

        if (self::STATE_DOMAIN == $ctx->subState) {
            $ctx->invalid = true;
            $ctx->invalid_reason = "Multiple at '@' symbols in email address";
            $ctx->invalid_reason_code = Err::MultipleAtSymbols();
        } elseif (self::STATE_AFTER_DOMAIN == $ctx->subState) {
            $ctx->invalid = true;
            $ctx->invalid_reason = "Stray at '@' symbol found after domain name";
            $ctx->invalid_reason_code = Err::StrayAtAfterDomain();
        } elseif (null !== $ctx->special_char_in_substate) {
            $ctx->invalid = true;
            $ctx->invalid_reason = "Invalid character found in email address local part: '{$ctx->special_char_in_substate}'";
            $ctx->invalid_reason_code = Err::InvalidCharacterInLocalPart();
        } elseif ($ctx->atom_before_quote) {
            $ctx->invalid = true;
            $ctx->invalid_reason = 'A quoted string in the local part must start it or follow a dot — text cannot immediately precede it';
            $ctx->invalid_reason_code = Err::MisplacedQuote();
        } elseif ($hasQuotedWord && !$this->options->allowObsLocalPart && $ctx->local_leading_dot) {
            $ctx->invalid = true;
            $ctx->invalid_reason = "Email address can not start with '.'";
            $ctx->invalid_reason_code = Err::LeadingDot();
        } elseif ($hasQuotedWord && !$this->options->allowObsLocalPart && $this->options->rejectC0Controls && $ctx->local_after_dot) {
            // Same split as validateLocalPart(): trailing dots stay legal in the
            // legacy (non-dot-atom) configuration for v2.x compatibility.
            $ctx->invalid = true;
            $ctx->invalid_reason = "Email address can not end with '.' before the '@'";
            $ctx->invalid_reason_code = Err::LocalPartContainsInvalidChars();
        } elseif ($ctx->local_mixed_words && $this->options->validateQuotedContent && !$this->options->allowObsLocalPart) {
            // RFC 5321 §4.1.2 Local-part is Dot-string / Quoted-string, so a
            // Quoted-string is the whole local part. RFC 5322 §3.4.1 still allows
            // word *("." word) as obs-local-part.
            $ctx->invalid = true;
            $ctx->invalid_reason = 'A quoted word cannot be joined to other words with \'.\'; quote the whole local part';
            $ctx->invalid_reason_code = Err::ObsLocalPartNotAllowed();
        } elseif ($ctx->local_atom_split_by_comment) {
            // The `@` confirms this was an addr-spec local part, so the comment
            // that split its atext (RFC 5322 §3.2.3) is invalid here.
            $ctx->invalid = true;
            $ctx->invalid_reason = 'A comment cannot appear between characters of an unquoted local part; separate with a dot or quote the local part';
            $ctx->invalid_reason_code = Err::AtextAfterComment();
        } elseif (
            $this->options->allowObsRoute
            && $ctx->in_angle_addr
            && $ctx->obs_route === ''
            && $ctx->local_part_parsed === ''
            && $ctx->quote_temp === ''
            && $ctx->address_temp === ''
            // An empty *quoted* local part (`<""@host>`) is a real local
            // part, not the "no local part" that starts an obs-route.
            && !$ctx->local_part_quoted
        ) {
            // RFC 5322 §4.4 obs-route: first `@` seen inside `<...>` with no
            // preceding local-part starts the source-route prefix. Consume
            // the remainder until `:` via STATE_OBS_ROUTE, then resume
            // addr-spec parsing with local-part reset.
            $ctx->state = self::STATE_OBS_ROUTE;
            $ctx->obs_route = '@';
        } else {
            $ctx->subState = self::STATE_DOMAIN;
            $ctx->local_after_dot = false;
            // A trailing quoted word after earlier words ("x"."y", x."y")
            // is the final word of an obs-local-part (RFC 5322 §3.4.1:
            // word *("." word), word = atom / quoted-string). Flush it onto
            // the accumulated local part, exactly as the dot handler flushes
            // earlier words — not a parser error.
            if ($ctx->address_temp !== '' && $ctx->quote_temp !== '') {
                $ctx->address_temp .= $ctx->quote_temp;
                $ctx->address_temp_quoted = true;
                $ctx->quote_temp = '';
            }
            // Append: inside <...> earlier words (`a.` in <a."b"@x>) are already in
            // local_part_parsed.
            if ($ctx->quote_temp !== '') {
                $ctx->local_part_parsed .= $ctx->quote_temp;
                $ctx->quote_temp = '';
                $ctx->local_part_quoted = true;
            } elseif ($ctx->address_temp !== '') {
                $ctx->local_part_parsed = $ctx->address_temp;
                $ctx->address_temp = '';
                $ctx->local_part_quoted = $ctx->address_temp_quoted;
                $ctx->address_temp_quoted = false;
                $ctx->address_temp_period = 0;
            }
        }
    }

    /**
     * STATE_ADDRESS non-atext handling — UTF-8 domain/local-part characters
     * (punycode-tested for the domain) plus rejection of other stray bytes.
     */
    private function handleAddressNonAtext(ParseContext $ctx, string $curChar): void
    {
        if (self::STATE_DOMAIN == $ctx->subState) {
            if ($this->isUtf8Char($curChar)) {
                $ctx->domain .= $curChar;
            } else {
                try {
                    // Test by trying to encode the current character into Punycode
                    // Punycode should match the traditional domain name subset of characters
                    $punycoded = idn_to_ascii($curChar);
                    if ($punycoded !== false && preg_match('/[a-z0-9\-]/', $punycoded)) {
                        $ctx->domain .= $curChar;
                    } else {
                        $ctx->invalid = true;
                    }
                } catch (\Exception $e) {
                    $this->log('warning', "Email\\Parse->parse - exception trying to convert character '{$curChar}' to punycode\n\$ctx->original_address: {$ctx->original_address}\n\$emails: {$ctx->emails}");
                    $ctx->invalid = true;
                }
                if ($ctx->invalid) {
                    $ctx->invalid_reason = "Invalid character found in domain of email address (please put in quotes if needed): '{$curChar}'";
                    $ctx->invalid_reason_code = Err::InvalidCharacterInDomain();
                }
            }
        } elseif (self::STATE_START === $ctx->subState || self::STATE_LOCAL_PART === $ctx->subState) {
            // Handle non-atext characters in both STATE_START and STATE_LOCAL_PART consistently
            if ($ctx->subState === self::STATE_START && $ctx->quote_temp !== '') {
                $ctx->address_temp .= $ctx->quote_temp;
                $ctx->address_temp_quoted = true;
                $ctx->quote_temp = '';
            } elseif ($ctx->subState === self::STATE_LOCAL_PART && $ctx->quote_temp !== '') {
                $ctx->local_part_parsed .= $ctx->quote_temp;
                $ctx->quote_temp = '';
                $ctx->local_part_quoted = true;
            }

            $ctx->local_after_dot = false;
            $isUtf8 = $this->isUtf8Char($curChar);

            if ($isUtf8 && $this->options->allowUtf8LocalPart) {
                // UTF-8 character allowed
                if ($ctx->subState === self::STATE_START) {
                    $ctx->address_temp .= $curChar;
                } else {
                    $ctx->local_part_parsed .= $curChar;
                }
            } elseif ($isUtf8) {
                // UTF-8 present but not allowed by rules — collect and reject in validateLocalPart()
                if ($ctx->subState === self::STATE_START) {
                    $ctx->address_temp .= $curChar;
                    // ??= preserves the first invalid character seen; later chars must not overwrite it
                    $ctx->special_char_in_substate = $ctx->special_char_in_substate ?? $curChar;
                } else {
                    $ctx->invalid = true;
                    $ctx->invalid_reason = "Invalid character found in email address local part: '{$curChar}'";
                    $ctx->invalid_reason_code = Err::InvalidCharacterInLocalPart();
                }
            } else {
                // Non-UTF-8, non-atext character
                if ($ctx->subState === self::STATE_START) {
                    // ??= preserves the first invalid character seen; later chars must not overwrite it
                    $ctx->special_char_in_substate = $ctx->special_char_in_substate ?? $curChar;
                    $ctx->address_temp .= $curChar;
                } else {
                    $ctx->invalid = true;
                    $ctx->invalid_reason = "Invalid character found in email address local part: '{$curChar}'";
                    $ctx->invalid_reason_code = Err::InvalidCharacterInLocalPart();
                }
            }
        } else {
            $ctx->invalid = true;
            $ctx->invalid_reason = "Invalid character found in email address (please put in quotes if needed): '{$curChar}'";
            $ctx->invalid_reason_code = Err::InvalidCharacterInAddress();
        }
    }

    /**
     * STATE_SQUARE_BRACKET: accumulate a domain-literal IP until the closing ']'.
     */
    private function handleStateSquareBracket(ParseContext $ctx, string $curChar): void
    {
        $ctx->original_address .= $curChar;
        if (']' == $curChar) {
            $ctx->subState = self::STATE_AFTER_DOMAIN;
            $ctx->state = self::STATE_ADDRESS;
        } else {
            $ctx->ip .= $curChar;
        }
    }

    /**
     * STATE_OBS_ROUTE (RFC 5322 §4.4): consume the `@host1,@host2:` source-route
     * prefix inside angle-addr. On `:` resume addr-spec parsing; an unterminated
     * route (`>` or end of input before `:`) is invalid.
     */
    private function handleStateObsRoute(ParseContext $ctx, string $curChar): void
    {
        $ctx->original_address .= $curChar;
        if (':' == $curChar) {
            $ctx->state = self::STATE_ADDRESS;
            $ctx->subState = self::STATE_LOCAL_PART;
            if (!preg_match(self::OBS_DOMAIN_LIST, $ctx->obs_route)) {
                $ctx->invalid = true;
                $ctx->invalid_reason = "Invalid source route: '{$ctx->obs_route}'";
                $ctx->invalid_reason_code = Err::DomainInvalid();
            }
        } elseif ('>' == $curChar) {
            // `<@host>` without a colon — incomplete obs-route.
            $ctx->invalid = true;
            $ctx->invalid_reason = 'Incomplete obs-route: missing colon before closing angle-bracket';
            $ctx->invalid_reason_code = Err::IncompleteAddress();
            $ctx->in_angle_addr = false;
            $ctx->state = self::STATE_ADDRESS;
            $ctx->subState = self::STATE_AFTER_DOMAIN;
        } else {
            $ctx->obs_route .= $curChar;
        }
    }

    /**
     * STATE_QUOTE: accumulate a quoted-string, honouring backslash escapes and
     * rejecting bare C0 controls, until the real closing quote returns to
     * STATE_ADDRESS.
     */
    private function handleStateQuote(ParseContext $ctx, string $curChar, int $i): void
    {
        $ctx->original_address .= $curChar;
        if ('"' == $curChar) {
            // RFC 5322 §3.2.4 / RFC 5321 §4.1.2: detect escaped quote by counting
            // consecutive backslashes immediately before this position. An odd count
            // means the quote is escaped (e.g. \" or \\\"); even count (incl. zero)
            // means it is the real closing delimiter.
            $backslashCount = 0;
            for ($j = $i - 1; $j >= 0; --$j) {
                if ('\\' == $ctx->chars[$j]) {
                    ++$backslashCount;
                } else {
                    break;
                }
            }
            if ($backslashCount && 1 == $backslashCount % 2) {
                // Odd number of backslashes = this quote is escaped
                $ctx->quote_temp .= $curChar;
            } else {
                // Even backslashes (or zero) = this is the real closing quote.
                // Record that a quote was seen so an *empty* quoted local-part
                // (`""@domain`) is still recognised as quoted — quote_temp is
                // empty in that case, so the '@' handler below can't tell. A
                // display-name quote self-corrects: the real local-part resets
                // this flag from address_temp_quoted when '@' is reached.
                $ctx->state = self::STATE_ADDRESS;
                $ctx->local_part_quoted = true;
                $ctx->after_closing_quote = true;
            }
        } elseif ($this->options->rejectC0Controls && 1 === strlen($curChar) && "\t" !== $curChar && (ord($curChar) < 32 || "\x7f" === $curChar)) {
            // qtext (RFC 5322 §3.2.4) excludes C0 controls; a bare CR or LF
            // inside a quoted-string is not valid (only a CRLF fold with WSP is).
            $ctx->invalid = true;
            $ctx->invalid_reason = 'Control character in quoted string';
            $ctx->invalid_reason_code = Err::InvalidCharInQuotedString();
        } else {
            $ctx->quote_temp .= $curChar;
        }
    }

    /**
     * STATE_COMMENT (RFC 5322 §3.2.2): accumulate comment text, tracking nesting
     * and quoted-pairs, and on close flag a comment that split a local-part atom.
     */
    private function handleStateComment(ParseContext $ctx, string $curChar): void
    {
        $ctx->original_address .= $curChar;
        if ($this->options->rejectC0Controls && 1 === strlen($curChar) && "\t" !== $curChar && (ord($curChar) < 32 || "\x7f" === $curChar)) {
            // ctext (RFC 5322 §3.2.3) excludes C0 controls; a bare CR or LF
            // inside a comment is not part of valid folding. Checked before the
            // quoted-pair target: a backslash does not make a control legal.
            $ctx->invalid = true;
            $ctx->invalid_reason = 'Control character in comment';
            $ctx->invalid_reason_code = Err::ControlCharInComment();
        } elseif ($this->options->rejectC1Controls && preg_match('/[\x{0080}-\x{009F}]/u', $curChar)) {
            // RFC 6532 §3.1: C1 controls (2-byte UTF-8) are prohibited in
            // internationalized content, comments included.
            $ctx->invalid = true;
            $ctx->invalid_reason = 'Control character in comment';
            $ctx->invalid_reason_code = Err::ControlCharInComment();
        } elseif ($ctx->comment_escaped) {
            // Target of a quoted-pair — literal, never structural.
            $ctx->comment_escaped = false;
            $ctx->comment_temp .= $curChar;
        } elseif ('\\' == $curChar) {
            // RFC 5322 §3.2.1: backslash starts a quoted-pair; the next
            // character is escaped (so "\)" does not close the comment).
            $ctx->comment_escaped = true;
        } elseif (')' == $curChar) {
            --$ctx->commentNestLevel;
            if ($ctx->commentNestLevel <= 0) {
                // End of comment - save it
                if ($ctx->comment_temp !== '') {
                    $ctx->comments[] = $ctx->comment_temp;
                    $ctx->comment_temp = '';
                }
                $ctx->state = self::STATE_ADDRESS;
                // Flag a comment that closed mid-word in the local part (before
                // `@`), so a token resuming the word can be rejected. Covers a
                // preceding atext run (address_temp/local_part_parsed) or a
                // preceding quoted-string (local_part_quoted) — "x"(c)y is as
                // invalid as x(c)y. Domain and display-name comments are excluded.
                if ((self::STATE_LOCAL_PART === $ctx->subState || self::STATE_START === $ctx->subState)
                    && ('' !== $ctx->address_temp || '' !== $ctx->local_part_parsed || $ctx->local_part_quoted)) {
                    $ctx->comment_after_local_atext = true;
                } elseif (self::STATE_DOMAIN === $ctx->subState && '' !== $ctx->domain && '.' !== substr($ctx->domain, -1)) {
                    $ctx->comment_after_domain_atext = true;
                }
            } else {
                // Nested comment closing parenthesis
                $ctx->comment_temp .= $curChar;
            }
        } elseif ('(' == $curChar) {
            ++$ctx->commentNestLevel;
            if ($ctx->commentNestLevel > 1) {
                // Nested comment opening parenthesis
                $ctx->comment_temp .= $curChar;
            }
        } else {
            // Regular comment character
            $ctx->comment_temp .= $curChar;
        }
    }

    /**
     * Resolves a pending quoted or temp buffer into the display name.
     *
     * Called when a display name is followed by an angle-addr (<local@domain>).
     * Periods in an unquoted name are invalid per RFC 5322 §3.4 — the display
     * name must be a phrase, and a period is not an atext character.
     */
    private function handleQuote(ParseContext $ctx): void
    {
        // Text pending before a quoted word belongs to the same phrase (RFC 5322
        // §3.2.5); join them in order so none of it leaks into the local part.
        if ($ctx->address_temp !== '' && $ctx->quote_temp !== '') {
            $ctx->address_temp .= $ctx->quote_temp;
            $ctx->address_temp_quoted = true;
            $ctx->quote_temp = '';
        }
        $ctx->atom_before_quote = false;
        $ctx->local_leading_dot = false;
        $ctx->local_mixed_words = false;
        $ctx->local_after_dot = false;

        if ($ctx->quote_temp !== '') {
            $ctx->name_parsed .= $ctx->quote_temp;
            $ctx->name_quoted = true;
            $ctx->quote_temp = '';
        } elseif ($ctx->address_temp !== '') {
            $ctx->name_parsed .= $ctx->address_temp;
            $ctx->name_quoted = $ctx->address_temp_quoted;
            $ctx->address_temp_quoted = false;
            $ctx->address_temp = '';
            if ($ctx->address_temp_period > 0) {
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Periods within the display name of an email address must appear in quotes, such as "John Q. Public" <john@qpublic.com> according to RFC 5322';
                $ctx->invalid_reason_code = Err::UnquotedPeriodInDisplayName();
            }
        }
    }

    /**
     * Validates the accumulated email address parts and appends the result to $emailAddresses.
     *
     * Runs post-parse validation: IP address range checks, domain punycode conversion,
     * domain name format validation (RFC 5321 §4.1.2, RFC 1035 §2.3.4), local-part
     * content validation, FQDN requirement, and length limits (RFC 5321 §4.5.3.1).
     *
     * @param array<int, array<string, mixed>> $emailAddresses Result list the parsed address is appended to
     *
     * @return bool True if the address was invalid, false if it was valid
     */
    private function addAddress(
        array &$emailAddresses,
        ParseContext $ctx,
        int $i
    ): bool {
        if (!$ctx->invalid) {
            if (filter_var($ctx->domain, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ||
                strncmp($ctx->domain, 'IPv6:', strlen('IPv6:')) === 0 ||
                preg_match('/^\d+\.\d+\.\d+\.\d+$/', $ctx->domain)) {
                $ctx->ip = $ctx->domain;
                $ctx->domain = '';
            }
            if ($ctx->address_temp !== '' || $ctx->quote_temp !== '') {
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Incomplete address';
                $ctx->invalid_reason_code = Err::IncompleteAddress();
                $this->log('error', "Email\\Parse->addAddress - corruption during parsing - leftovers:\n\$i: {$i}\n\$ctx->address_temp : {$ctx->address_temp}\n\$ctx->quote_temp: {$ctx->quote_temp}\n");
            } elseif ($ctx->ip !== '' && $ctx->domain !== '') {
                // Error - this should never occur
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Confusion during parsing';
                $ctx->invalid_reason_code = Err::ParserConfusion();
                $this->log('error', "Email\\Parse->addAddress - both an IP address '{$ctx->ip}' and a domain '{$ctx->domain}' found for the email address '{$ctx->original_address}'\n");
            } elseif ($ctx->ip !== '' && !$this->options->allowDomainLiteral) {
                // RFC 5321 §4.1.3 address-literal, disabled by allowDomainLiteral. A bare
                // dotted quad is stored as a literal too, so it is rejected the same way.
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Domain literal not allowed: [' . $ctx->ip . ']';
                $ctx->invalid_reason_code = Err::DomainLiteralNotAllowed();
            } elseif ($ctx->ip !== '') {
                if (filter_var($ctx->ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                    if ($this->options->validateIpGlobalRange && !$this->validateIpGlobalRange($ctx->ip, FILTER_FLAG_IPV4)) {
                        $ctx->invalid = true;
                        $ctx->invalid_reason = 'IP address invalid: \'' . $ctx->ip . '\' does not appear to be a valid IP address in the global range';
                        $ctx->invalid_reason_code = Err::IpNotInGlobalRange();
                    }
                } elseif (strncmp($ctx->ip, 'IPv6:', strlen('IPv6:')) === 0) {
                    $tempIp = str_replace('IPv6:', '', $ctx->ip);
                    if (filter_var($tempIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                        if ($this->options->validateIpGlobalRange && !$this->validateIpGlobalRange($tempIp, FILTER_FLAG_IPV6)) {
                            $ctx->invalid = true;
                            $ctx->invalid_reason = 'IP address invalid: \'' . $ctx->ip . '\' does not appear to be a valid IPv6 address in the global range';
                            $ctx->invalid_reason_code = Err::Ipv6NotInGlobalRange();
                        }
                    } else {
                        $ctx->invalid = true;
                        $ctx->invalid_reason = 'IP address invalid: \'' . $ctx->ip . '\' does not appear to be a valid IP address';
                        $ctx->invalid_reason_code = Err::InvalidIpAddress();
                    }
                } else {
                    $ctx->invalid = true;
                    $ctx->invalid_reason = 'IP address invalid: \'' . $ctx->ip . '\' does not appear to be a valid IP address';
                    $ctx->invalid_reason_code = Err::InvalidIpAddress();
                }
            } elseif ($ctx->domain !== '') {
                // DNS root-label dot ("example.com.", RFC 1034 §3.1 presentation form).
                // Neither RFC 5321 §4.1.2 Domain nor RFC 5322 dot-atom allows it: rejected
                // under rejectTrailingDot (the RFC presets), else stripped for leniency.
                if (substr_compare($ctx->domain, '.', -strlen('.')) === 0) {
                    if ($this->options->rejectTrailingDot) {
                        $ctx->invalid = true;
                        $ctx->invalid_reason = 'Domain must not end with a trailing dot';
                        $ctx->invalid_reason_code = Err::TrailingDotNotAllowed();
                    } else {
                        $ctx->domain = (string) substr($ctx->domain, 0, -1);
                    }
                }
            }
            // RFC 5321 §4.1.2 Domain is ASCII; U-labels need RFC 6531 (allowUtf8Domain).
            if (!$ctx->invalid && !$this->options->allowUtf8Domain && preg_match('/[\x80-\xFF]/', $ctx->domain)) {
                $ctx->invalid = true;
                $ctx->invalid_reason = "UTF-8 characters not allowed in domain: {$ctx->domain}";
                $ctx->invalid_reason_code = Err::Utf8NotAllowedInDomain();
            }
            if (!$ctx->invalid && $ctx->domain !== '') {
                // NFC-normalize internationalized domain before punycode conversion
                // RFC 6531 §3.3 / RFC 5891 §5.2: U-labels must be in NFC before IDNA processing
                if ($this->options->applyNfcNormalization) {
                    $nfc = $this->normalizeUtf8($ctx->domain);
                    if ($nfc !== false) {
                        $ctx->domain = $nfc;
                    }
                }

                $domainAscii = $this->normalizeDomainAscii($ctx->domain);
                if ($domainAscii === null) {
                    $ctx->invalid = true;
                    $ctx->invalid_reason = "Can't convert domain {$ctx->domain} to punycode";
                    $ctx->invalid_reason_code = Err::PunycodeConversionFailed();
                } else {
                    if ($domainAscii !== $ctx->domain) {
                        $ctx->domain_ascii = $domainAscii;
                    }
                    $result = $this->validateDomainName($domainAscii);
                    if (!$result['valid']) {
                        $ctx->invalid = true;
                        $ctx->invalid_reason = isset($result['reason']) ? 'Domain invalid: '.$result['reason'] : 'Domain invalid for some unknown reason';
                        $ctx->invalid_reason_code = $result['code'] ?? Err::DomainInvalid();
                    }
                }
            }
        }

        // Prepare some of the fields needed
        $ctx->name_parsed = rtrim($ctx->name_parsed);
        $ctx->original_address = rtrim($ctx->original_address);
        $name = $ctx->name_quoted ? "\"{$ctx->name_parsed}\"" : $ctx->name_parsed;
        $localPart = $ctx->local_part_quoted ? "\"{$ctx->local_part_parsed}\"" : $ctx->local_part_parsed;
        $domainPart = $ctx->ip ? '['.$ctx->ip.']' : $ctx->domain;

        if (!$ctx->invalid) {
            if (0 == strlen($domainPart)) {
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Email address needs a domain after the \'@\'';
                $ctx->invalid_reason_code = Err::MissingDomain();
            }
        }

        // RFC 5322 §3.2.5 phrase validation for unquoted display names.
        // A phrase is 1*word where each word is an atom (atext + CFWS) or quoted-string.
        // Quoted display names are already phrase-valid; an unquoted name must contain
        // only atext characters and whitespace. The parser's state machine already
        // catches unquoted periods (UnquotedPeriodInDisplayName); this check adds
        // rejection of non-atext bytes such as stray UTF-8 in an unquoted name.
        if (!$ctx->invalid
            && $this->options->validateDisplayNamePhrase
            && !$ctx->name_quoted
            && $ctx->name_parsed !== ''
            && !preg_match('#^[A-Za-z0-9!\#$%&\'*+\-/=?^_`{|}~ \t]+$#', $ctx->name_parsed)
        ) {
            $ctx->invalid = true;
            $ctx->invalid_reason = "Display name '{$ctx->name_parsed}' must be a quoted-string or atext-only phrase per RFC 5322 §3.2.5";
            $ctx->invalid_reason_code = Err::InvalidDisplayNamePhrase();
        }

        // RFC 5322 §3.4 angle-addr = [CFWS] "<" addr-spec ">" [CFWS]. Checked after
        // the structural errors above so they keep precedence, and before the
        // normalizer so it never sees an address that is about to be rejected.
        if (!$ctx->invalid && $ctx->in_angle_addr) {
            $ctx->invalid = true;
            $ctx->invalid_reason = "No closing angle bracket: '>'";
            $ctx->invalid_reason_code = Err::IncompleteAddress();
        }

        // RFC 5322 §3.4 mailbox = name-addr / addr-spec: a display name needs an
        // angle-addr.
        if (!$ctx->invalid
            && !$this->options->allowNameWithoutAngleAddr
            && !$ctx->had_angle_addr
            && ($ctx->name_parsed !== '' || $ctx->name_empty_quoted)
        ) {
            $ctx->invalid = true;
            $ctx->invalid_reason = "Display name '{$ctx->name_parsed}' must be followed by an address in angle brackets";
            $ctx->invalid_reason_code = Err::NameWithoutAngleAddr();
        }

        // Unified local-part validation. Dispatched through validateLocalPart(),
        // a deprecated but backward-compatible extension point (removed in 4.0),
        // so it still receives the legacy accumulator-array shape it always took.
        if (!$ctx->invalid) {
            /** @psalm-suppress DeprecatedMethod Intentional BC hook so subclass overrides still fire; see validateLocalPart(). */
            $result = $this->validateLocalPart([
                'local_part_parsed' => $ctx->local_part_parsed,
                'local_part_quoted' => $ctx->local_part_quoted,
            ]);
            if (!$result['valid']) {
                $ctx->invalid = true;
                $ctx->invalid_reason = $result['reason'];
                $ctx->invalid_reason_code = $result['code'] ?? null;
            } elseif ($result['normalized'] !== null) {
                // Apply NFC normalization result to the parsed local-part and re-derive display form
                $ctx->local_part_parsed = $result['normalized'];
                $localPart = $ctx->local_part_quoted
                    ? "\"{$ctx->local_part_parsed}\""
                    : $ctx->local_part_parsed;
            }

            // Optional caller-supplied local-part normalizer — invoked after structural
            // validation so the callback only sees addresses that already conform to
            // the configured ParseOptions rules. Typical uses: Gmail dot-insensitivity
            // (`john.doe` → `johndoe`), plus-addressing (`user+tag` → `user`), or any
            // domain-specific canonicalization. The returned string replaces
            // local_part_parsed and the display form is re-derived; `original_address`
            // still preserves the verbatim input.
            if (!$ctx->invalid && $this->options->localPartNormalizer !== null) {
                $normalizer = $this->options->localPartNormalizer;
                $normalized = $normalizer($ctx->local_part_parsed, $ctx->domain);
                if ($normalized !== $ctx->local_part_parsed) {
                    $ctx->local_part_parsed = $normalized;
                    $localPart = $ctx->local_part_quoted
                        ? "\"{$ctx->local_part_parsed}\""
                        : $ctx->local_part_parsed;
                }
            }
        }

        // FQDN check
        if (!$ctx->invalid && $this->options->requireFqdn && $ctx->domain !== '') {
            $dotPos = strpos($ctx->domain, '.');
            if ($dotPos === false || $dotPos === 0 || $dotPos === strlen($ctx->domain) - 1) {
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Domain must be a fully-qualified domain name';
                $ctx->invalid_reason_code = Err::FqdnRequired();
            }
        }

        // RFC 5321 §4.5.3.1: all limits are in octets (bytes), not characters.
        // For quoted local-parts the wire form adds 2 DQUOTE bytes to the length.
        if (!$ctx->invalid && $this->options->enforceLengthLimits) {
            $limits = $this->options->getLengthLimits();
            // RFC 5321 §4.5.3.1.1: local-part max 64 octets (wire form includes DQUOTE for quoted strings)
            $localPartWireLen = $ctx->local_part_quoted
                ? strlen($ctx->local_part_parsed) + 2
                : strlen($ctx->local_part_parsed);

            if ($localPartWireLen > $limits->maxLocalPartLength) {
                $ctx->invalid = true;
                $ctx->invalid_reason = "Email address before the '@' can not be greater than {$limits->maxLocalPartLength} octets per RFC 5321";
                $ctx->invalid_reason_code = Err::LocalPartTooLong();
            } elseif (($localPartWireLen + 1 + strlen($domainPart)) > $limits->maxTotalLength) {
                $ctx->invalid = true;
                $ctx->invalid_reason = "Email addresses can not be greater than {$limits->maxTotalLength} octets per RFC 3696 EID 1690";
                $ctx->invalid_reason_code = Err::TotalLengthExceeded();
            }
        }

        // Build the email address hash
        $emailAddrDef = ['address' => '',
                        'simple_address' => '',
                        'original_address' => rtrim($ctx->original_address),
                        'name' => $name,
                        'name_parsed' => $ctx->name_parsed,
                        'local_part' => $localPart,
                        'local_part_parsed' => $ctx->local_part_parsed,
                        'domain_part' => $domainPart,
                        'domain' => $ctx->domain,
                        'domain_ascii' => $this->options->includeDomainAscii ? ($ctx->domain_ascii ?? null) : null,
                        'ip' => $ctx->ip,
                        'invalid' => $ctx->invalid,
                        'invalid_reason' => $ctx->invalid_reason,
                        'invalid_reason_code' => $ctx->invalid_reason_code,
                        'comments' => $ctx->comments,
                        'obs_route' => $ctx->obs_route !== '' ? $ctx->obs_route : null,
                        'domain_is_suspicious' => $this->isDomainConfusable($ctx->domain), ];

        // Build the proper address by hand (has comments stripped out and should have quotes in the proper places)
        if (!$emailAddrDef['invalid']) {
            $emailAddrDef['simple_address'] = "{$emailAddrDef['local_part']}@{$emailAddrDef['domain_part']}";
            $properAddress = $emailAddrDef['name'] ? "{$emailAddrDef['name']} <{$emailAddrDef['local_part']}@{$emailAddrDef['domain_part']}>" : $emailAddrDef['simple_address'];
            $emailAddrDef['address'] = $properAddress;
        }

        $emailAddresses[] = $emailAddrDef;

        return $emailAddrDef['invalid'];
    }

    /**
     * Returns true if the character is a non-ASCII byte (multi-byte UTF-8 code point).
     * The first byte of any multi-byte UTF-8 sequence is always >= 0x80.
     * @param string $char
     */
    protected function isUtf8Char($char): bool
    {
        return ord($char[0]) > 127;
    }

    /**
     * Whether a domain looks like a mixed-script / confusable (homograph) spoof —
     * e.g. `аpple.com` with a Cyrillic `а`. Uses the intl Spoofchecker's default
     * checks on the Unicode (U-label) domain. Off unless
     * ParseOptions::$detectConfusableDomain is set; a legitimate single-script
     * international domain (e.g. `почта.рф`) is not flagged. Security-policy
     * signal, not an RFC validity check.
     * @param string $domain
     */
    private function isDomainConfusable($domain): bool
    {
        if ($domain === '' || !$this->options->detectConfusableDomain || !class_exists('Spoofchecker')) {
            return false;
        }

        if ($this->spoofchecker === null) {
            $this->spoofchecker = new \Spoofchecker();
        }

        return $this->spoofchecker->isSuspicious($domain);
    }

    /**
     * Unified local-part validation based on ParseOptions rule properties.
     *
     * @deprecated 3.9.0 Not a supported extension point going forward — customize
     *             validation through ParseOptions, not by overriding this. Kept
     *             with its original array signature for backward compatibility;
     *             private in 4.0, where overrides are no longer called (an
     *             override raises a runtime notice since 3.10). Receives the accumulator keys it reads:
     *             `local_part_parsed` (string) and `local_part_quoted` (bool).
     *
     * @param array{local_part_parsed: string, local_part_quoted: bool} $emailAddress
     * @return array{valid: bool, reason: ?string, code: ?ParseErrorCode, normalized: ?string}
     */
    protected function validateLocalPart($emailAddress): array
    {
        $opts = $this->options;
        $localPart = $emailAddress['local_part_parsed'];
        $quoted = $emailAddress['local_part_quoted'];

        // RFC 6531 §3.3 / RFC 6532 §3.2: gate UTF-8 presence before other checks
        // (allowUtf8LocalPart is false in rfc5321() and rfc5322() presets)
        $hasUtf8 = (bool) preg_match('/[^\x00-\x7F]/', $localPart);
        if ($hasUtf8 && !$opts->allowUtf8LocalPart) {
            return ['valid' => false, 'reason' => 'UTF-8 characters not allowed in local part', 'code' => Err::Utf8NotAllowedInLocalPart(), 'normalized' => null];
        }

        // Quoted-string content validation (RFC 5321 §4.1.2 qtextSMTP, RFC 5322 §3.2.4 qtext)
        if ($quoted) {
            if (!$opts->allowQuotedString) {
                return ['valid' => false, 'reason' => 'Quoted local part not allowed', 'code' => Err::QuotedStringNotAllowed(), 'normalized' => null];
            }
            if ($opts->rejectEmptyQuotedLocalPart && $localPart === '') {
                return ['valid' => false, 'reason' => 'Empty quoted local part not allowed', 'code' => Err::EmptyQuotedLocalPart(), 'normalized' => null];
            }

            if ($opts->validateQuotedContent) {
                $len = strlen($localPart);
                for ($i = 0; $i < $len; $i++) {
                    $byte = ord($localPart[$i]);

                    if ($localPart[$i] === '\\') {
                        // quoted-pair: must be followed by a valid character
                        if ($i + 1 >= $len) {
                            return ['valid' => false, 'reason' => 'Trailing backslash in quoted string', 'code' => Err::TrailingBackslashInQuotedString(), 'normalized' => null];
                        }
                        $nextByte = ord($localPart[$i + 1]);
                        // RFC 5321 §4.1.2 quoted-pairSMTP: backslash followed by %d32-126
                        if ($nextByte < 32 || $nextByte > 126) {
                            return ['valid' => false, 'reason' => 'Invalid escaped character in quoted string', 'code' => Err::InvalidEscapedCharInQuotedString(), 'normalized' => null];
                        }
                        // Skip both the backslash and its escape target; they form one
                        // quoted-pair and must not be re-checked against qtextSMTP below
                        // (which would otherwise reject the backslash as byte 92).
                        ++$i;

                        continue;
                    }

                    // UTF-8 multibyte in quoted string (internationalized)
                    if ($opts->allowUtf8LocalPart && $byte > 127) {
                        continue;
                    }

                    // qtextSMTP: %d32-33 / %d35-91 / %d93-126
                    // Reject: NUL, C0 controls, DQUOTE(%d34), backslash(%d92), DEL(%d127+)
                    if ($byte <= 31 || $byte == 34 || $byte == 92 || $byte >= 127) {
                        return ['valid' => false, 'reason' => 'Invalid character in quoted string: byte ' . $byte, 'code' => Err::InvalidCharInQuotedString(), 'normalized' => null];
                    }
                }

                // C1 control check for internationalized quoted content
                if ($opts->rejectC1Controls && preg_match('/[\x{0080}-\x{009F}]/u', $localPart)) {
                    return ['valid' => false, 'reason' => 'C1 control character in quoted string', 'code' => Err::C1ControlInQuotedString(), 'normalized' => null];
                }
            }

            return ['valid' => true, 'reason' => null, 'code' => null, 'normalized' => null];
        }

        // Unquoted local part validation

        // RFC 5321 §4.1.2: atext and qtextSMTP both exclude C0 control characters.
        // RFC 6530 §10.1: C1 control characters (U+0080-U+009F) are also prohibited
        // in internationalized email addresses (they are valid UTF-8 but meaningless).
        if ($opts->rejectC0Controls && preg_match('/[\x00-\x1F]/', $localPart)) {
            return ['valid' => false, 'reason' => 'C0 control character in local part', 'code' => Err::C0ControlInLocalPart(), 'normalized' => null];
        }
        if ($opts->rejectC1Controls && preg_match('/[\x{0080}-\x{009F}]/u', $localPart)) {
            return ['valid' => false, 'reason' => 'C1 control character in local part', 'code' => Err::C1ControlInLocalPart(), 'normalized' => null];
        }

        // NFC normalization: apply and return normalized form for caller to store
        $normalizedLocalPart = null;
        if ($opts->applyNfcNormalization) {
            $nfc = $this->normalizeUtf8($localPart);
            if ($nfc === false) {
                return ['valid' => false, 'reason' => 'Local part cannot be NFC normalized', 'code' => Err::LocalPartCannotBeNormalized(), 'normalized' => null];
            }
            if ($nfc !== $localPart) {
                $normalizedLocalPart = $nfc;
                $localPart = $nfc;
            }
        }

        // UTF-8 encoding validation. Use a PCRE `//u` match rather than
        // mb_check_encoding(): the latter's strictness about lone continuation
        // bytes varies by PHP version (7.1-7.3 accept some that 7.4+ reject),
        // whereas the PCRE UTF-8 validity check is consistent across versions.
        if ($hasUtf8 && preg_match('//u', $localPart) === false) {
            return ['valid' => false, 'reason' => 'Invalid UTF-8 encoding in local part', 'code' => Err::InvalidUtf8Encoding(), 'normalized' => null];
        }

        // Build the validation pattern for unquoted local-parts.
        // atext (RFC 5322 §3.2.3): A-Z a-z 0-9 ! # $ % & ' * + - / = ? ^ _ ` { | } ~
        // RFC 6531 §3.3 extends atext with Unicode letters and digits (\p{L}\p{N}).
        if ($opts->allowUtf8LocalPart) {
            $dotAtomPattern = "/^[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~\\p{L}\\p{N}]+(?:\\.[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~\\p{L}\\p{N}]+)*$/u";
        } else {
            $dotAtomPattern = "/^[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~]+(?:\\.[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~]+)*$/";
        }

        if ($opts->allowObsLocalPart) {
            // obs-local-part (RFC 5322 §4.4): dots permitted anywhere — leading, trailing, consecutive
            $pattern = $opts->allowUtf8LocalPart
                ? "/^[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~.\\p{L}\\p{N}]+$/u"
                : "/^[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~.]+$/";
        } elseif ($opts->rejectC0Controls) {
            // dot-atom-text (RFC 5322 §3.2.3): 1*atext *("." 1*atext) — no leading, trailing, or consecutive dots
            $pattern = $dotAtomPattern;
        } else {
            // Legacy/non-strict: the state machine already rejects leading/consecutive dots;
            // trailing dots are permitted here for backward compatibility with v2.x.
            if ($opts->allowUtf8LocalPart) {
                $pattern = "/^[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~\\p{L}\\p{N}]+(?:\\.[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~\\p{L}\\p{N}]+)*\\.?$/u";
            } else {
                $pattern = "/^[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~]+(?:\\.[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~]+)*\\.?$/";
            }
        }

        if (!preg_match($pattern, $localPart)) {
            return ['valid' => false, 'reason' => 'Local part contains invalid characters', 'code' => Err::LocalPartContainsInvalidChars(), 'normalized' => null];
        }

        return ['valid' => true, 'reason' => null, 'code' => null, 'normalized' => $normalizedLocalPart];
    }

    /**
     * Normalize a UTF-8 string using NFC normalization form.
     * RFC 6532 §3.1 recommends NFC normalization for internationalized email addresses.
     *
     * @param string $str The string to normalize
     * @return string|false The normalized string, or false on failure
     */
    protected function normalizeUtf8($str)
    {
        // Invalid UTF-8 cannot be normalized. The PCRE `//u` validity check is
        // consistent across PHP versions, unlike Normalizer::normalize(), whose
        // handling of malformed input differs on 7.1-7.3 vs 7.4+.
        if (preg_match('//u', $str) === false) {
            return false;
        }

        if (!function_exists('normalizer_normalize')) {
            // Intl extension not available, return as-is
            return $str;
        }

        $normalized = \Normalizer::normalize($str, \Normalizer::NFC);

        return $normalized === false ? false : $normalized;
    }

    /**
     * Convert domain to ASCII (punycode/A-label) form via IDNA UTS#46 (RFC 5891/5892).
     *
     * Returns the domain unchanged if it is already pure ASCII. Returns null if
     * conversion fails (caller should reject the address).
     * @param string $domain
     */
    protected function normalizeDomainAscii($domain): ?string
    {
        if ($domain === '' || !preg_match('/[^\x00-\x7F]/', $domain)) {
            return $domain;
        }

        // When `strictIdna` is enabled, apply full IDNA2008 conformance:
        //   - USE_STD3_RULES: reject labels containing characters outside LDH (RFC 5891 §4.4).
        //   - CHECK_BIDI: enforce the Bidi rule for labels with RTL characters (RFC 5893).
        //   - CHECK_CONTEXTJ: enforce CONTEXTJ rules for U+200C / U+200D (RFC 5892 Appendix A).
        //   - NONTRANSITIONAL_TO_ASCII: treat IDNA2008 deviations (ß, ς, etc.) literally
        //     instead of the IDNA2003 mapping — required for full RFC 5891 compliance.
        // Without strictIdna the checks stay permissive, but processing is still
        // nontransitional: IDNA_DEFAULT is transitional in the polyfill and in older
        // ICU, so the same domain would otherwise encode differently by environment
        // (UTS #46 deprecated transitional processing in 15.1).
        $flags = $this->options->strictIdna
            ? IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ | IDNA_NONTRANSITIONAL_TO_ASCII
            : IDNA_NONTRANSITIONAL_TO_ASCII;

        $idnaInfo = [];
        $ascii = idn_to_ascii($domain, $flags, INTL_IDNA_VARIANT_UTS46, $idnaInfo);

        if ($ascii === false) {
            return null;
        }

        // Under strictIdna, idn_to_ascii() may still return a string while reporting
        // errors in $idnaInfo['errors']. Treat any reported error as a conversion failure.
        if ($this->options->strictIdna && ($idnaInfo['errors'] ?? 0) !== 0) {
            return null;
        }

        return $ascii;
    }

    /**
     * Validates the ASCII (punycode) form of a domain name.
     *
     * Enforces RFC 5321 §4.1.2 + RFC 1035 §2.3.4 domain label rules:
     *   - Max 255 octets total (RFC 5321 §4.5.3.1.2)
     *   - Each label at most maxDomainLabelLength octets (RFC 1035 §2.3.4: 63)
     *   - Labels contain only [A-Za-z0-9-] (letters, digits, hyphen)
     *   - Labels may not start or end with a hyphen (RFC 1035 §2.3.4)
     *   - RFC 1123 §2.1 relaxed the original restriction that allowed labels starting
     *     with a letter only, permitting labels that start with a digit.
     *
     * @param string $domain The ASCII domain name to validate (after punycode conversion)
     *
     * @deprecated 3.10 Not an extension point: private in 4.0, where overrides are
     *             no longer called. Configure validation through ParseOptions.
     *
     * @return array{valid: bool, reason?: string, code?: ParseErrorCode}
     */
    protected function validateDomainName($domain): array
    {
        // RFC 5321 §4.5.3.1.2: total domain length limit is in octets
        if (strlen($domain) > 255) {
            return ['valid' => false, 'reason' => 'Domain name too long', 'code' => Err::DomainTooLong()];
        } else {
            // $domain is always ASCII here (post-punycode, via normalizeDomainAscii),
            // so a plain explode on the label separator is sufficient. This avoids
            // mb_regex_encoding(), deprecated since PHP 8.6 (the underlying oniguruma
            // library is no longer maintained). See GitHub issue #57.
            // Labels are guaranteed non-empty: the state machine rejects consecutive
            // and edge dots (ConsecutiveDots) before the domain validator runs.
            $parts = explode('.', $domain);
            $maxLabelLen = $this->options->getLengthLimits()->maxDomainLabelLength;
            foreach ($parts as $part) {
                if (strlen($part) > $maxLabelLen) {
                    return ['valid' => false, 'reason' => "Domain name part '{$part}' must be less than {$maxLabelLen} octets", 'code' => Err::DomainLabelTooLong()];
                }
                if (!preg_match('/^[a-zA-Z0-9\-]+$/', $part)) {
                    return ['valid' => false, 'reason' => "Domain name '{$domain}' can only contain letters a through z, numbers 0 through 9 and hyphen.  The part '{$part}' contains characters outside of that range.", 'code' => Err::DomainContainsInvalidChars()];
                }
                if ('-' == substr($part, 0, 1) || '-' == substr($part, -1)) {
                    return ['valid' => false, 'reason' => "Parts of the domain name '{$domain}' can not start or end with '-'.  This part does: {$part}", 'code' => Err::DomainLabelStartsOrEndsWithHyphen()];
                }
            }
        }

        return ['valid' => true];
    }
}
