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
     * domain is a dot-atom (atext §3.2.3, plus UTF-8 per RFC 6532 §3.2) or a literal.
     */
    private const OBS_DOMAIN_LIST = '/\A@(?<d>(?<w>(?:[ \t]|\r\n[ \t]|(?<c>\((?:[^()\\\\\x00-\x08\x0A-\x1F\x7F]|\r\n[ \t]|\\\\[^\x00-\x08\x0A-\x1F\x7F]|(?&c))*+\)))*+)(?:(?<a>[A-Za-z0-9!#$%&\'*+\-\/=?^_`{|}~\x80-\xFF]++)(?:(?&w)\.(?&w)(?&a))*+|\[[\x20-\x5A\x5E-\x7E]*\])(?&w))(?:,(?&w)(?:@(?&d))?)*+\z/D';

    /** One well-formed UTF-8 character (RFC 3629 §4), else a single byte. */
    private const UTF8_CHAR = '/[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}|[\x80-\xFF]/s';

    /** Non-global IPv4 and IPv6 blocks, as FILTER_FLAG_GLOBAL_RANGE has them (RFC 6890). */
    private const NON_GLOBAL_RANGES = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24',
        '203.0.113.0/24', '240.0.0.0/4',
        '::/127', '::ffff:0:0/96', '100::/64', '2001::/23', '2001:db8::/32', '2002::/16', 'fc00::/7', 'fe80::/10',
    ];

    /** atext (RFC 5322 §3.2.3), as a lookup map: tested for every character. */
    private const ATEXT = [
        'a' => true, 'b' => true, 'c' => true, 'd' => true, 'e' => true, 'f' => true, 'g' => true, 'h' => true, 'i' => true, 'j' => true, 'k' => true, 'l' => true, 'm' => true,
        'n' => true, 'o' => true, 'p' => true, 'q' => true, 'r' => true, 's' => true, 't' => true, 'u' => true, 'v' => true, 'w' => true, 'x' => true, 'y' => true, 'z' => true,
        'A' => true, 'B' => true, 'C' => true, 'D' => true, 'E' => true, 'F' => true, 'G' => true, 'H' => true, 'I' => true, 'J' => true, 'K' => true, 'L' => true, 'M' => true,
        'N' => true, 'O' => true, 'P' => true, 'Q' => true, 'R' => true, 'S' => true, 'T' => true, 'U' => true, 'V' => true, 'W' => true, 'X' => true, 'Y' => true, 'Z' => true,
        '0' => true, '1' => true, '2' => true, '3' => true, '4' => true, '5' => true, '6' => true, '7' => true, '8' => true, '9' => true,
        '!' => true, '#' => true, '$' => true, '%' => true, '&' => true, '\'' => true, '*' => true, '+' => true, '-' => true, '/' => true,
        '=' => true, '?' => true, '^' => true, '_' => true, '`' => true, '{' => true, '|' => true, '}' => true, '~' => true,
    ];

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
        // filter_var() judges an embedded IPv4 (RFC 5321 §4.1.3 IPv6v4-comp) by its spelling.
        if (strpos($ip, ':') !== false && strpos($ip, '.') !== false && ($packed = inet_pton($ip)) !== false) {
            $ip = implode(':', str_split(bin2hex($packed), 4));
        }

        // PHP 8.2+ exposes FILTER_FLAG_GLOBAL_RANGE. Look it up via constant() so
        // static analyzers running against a PHP 8.1 baseline do not flag it as
        // an undefined reference.
        if (defined('FILTER_FLAG_GLOBAL_RANGE')) {
            /** @var int $globalRangeFlag */
            $globalRangeFlag = constant('FILTER_FLAG_GLOBAL_RANGE');

            return filter_var($ip, FILTER_VALIDATE_IP, $ipType | $globalRangeFlag) !== false;
        }

        // PHP < 8.2
        $address = inet_pton($ip);
        if ($address === false) {
            return false;
        }
        foreach (self::NON_GLOBAL_RANGES as $range) {
            [$network, $bits] = explode('/', $range);
            $network = (string) inet_pton($network);
            $bytes = intdiv((int) $bits, 8);
            $mask = chr(0xFF << (8 - (int) $bits % 8) & 0xFF);
            if (strlen($network) === strlen($address)
                && strncmp($network, $address, $bytes) === 0
                && ($bytes === strlen($address) || ($network[$bytes] & $mask) === ($address[$bytes] & $mask))) {
                return false;
            }
        }

        return true;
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
        // A truncated UTF-8 sequence must not take the delimiter after it along, so
        // malformed input is split with every stray byte on its own.
        $malformed = in_array(strtoupper($encoding), ['UTF-8', 'UTF8'], true) && !mb_check_encoding($emails, 'UTF-8');
        if ($malformed) {
            preg_match_all(self::UTF8_CHAR, $emails, $matches);
            $chars = $matches[0];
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
        $ctx->allowFolding = isset($allowedWhitespace["\r"], $allowedWhitespace["\n"]);
        // A normalizer callback can reach the options through the deprecated setters;
        // the running parse keeps the configuration it started with.
        $ctx->options = $this->options->localPartNormalizer !== null ? clone $this->options : $this->options;

        $curChar = '';
        for ($i = 0; $i < $len; ++$i) {
            $prevChar = $curChar; // Previous Character
            $curChar = $chars[$i]; // Current Character

            // Inside an atom, take the rest of its atext at once. The first character
            // went through handleStateAddress(), so no flag is pending; a separator or
            // banned character still does.
            if (self::STATE_ADDRESS === $ctx->state
                && isset(self::ATEXT[$curChar], self::ATEXT[$prevChar])
                && !isset($ctx->separators[$curChar]) && !isset($ctx->bannedChars[$curChar])) {
                $run = $curChar;
                while ($i + 1 < $len && isset(self::ATEXT[$chars[$i + 1]])
                    && !isset($ctx->separators[$chars[$i + 1]]) && !isset($ctx->bannedChars[$chars[$i + 1]])) {
                    $curChar = $chars[++$i];
                    $run .= $curChar;
                }
                $ctx->original_address .= $run;
                if (self::STATE_LOCAL_PART === $ctx->subState) {
                    $ctx->local_part_parsed .= $run;
                } elseif (self::STATE_DOMAIN === $ctx->subState) {
                    $ctx->domain .= $run;
                } else {
                    $ctx->address_temp .= $run;
                }

                continue;
            }

            if ($malformed && self::STATE_SKIP_AHEAD !== $ctx->state && $curChar > "\x7f" && 1 === strlen($curChar)) {
                // RFC 3629 §3 / RFC 6532 §3.1: not UTF-8.
                $ctx->original_address .= $curChar;
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Invalid UTF-8 encoding';
                $ctx->invalid_reason_code = Err::InvalidUtf8Encoding();
                $this->enterSkipAhead($ctx, $curChar, $i);

                continue;
            }
            switch ($ctx->state) {
                case self::STATE_SKIP_AHEAD:
                    $i = $this->handleStateSkipAhead($ctx, $i);
                    $curChar = $chars[$i];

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
                    $this->handleStateObsRoute($ctx, $curChar, $i);

                    break;
                case self::STATE_QUOTE:
                    $i = $this->handleStateQuote($ctx, $curChar, $i);
                    $curChar = $chars[$i];

                    break;
                case self::STATE_COMMENT:
                    $this->handleStateComment($ctx, $curChar, $i);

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

            if (self::STATE_END_ADDRESS == $ctx->state) {
                if ($ctx->original_address !== '' && !$this->isEmptyElement($ctx)
                    && $this->addAddress($emailAddresses, $ctx, $i)) {
                    $reason = $success ? 'Invalid email address' : 'Invalid email addresses';
                    $success = false;
                }
                if (!$multiple) {
                    // Text after the address is ignored.
                    return $emailAddresses[0];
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
                $this->enterSkipAhead($ctx, $curChar, $i);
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
        }

        // Did we find no email addresses at all? An empty local-part only counts as
        // "no address" when it is unquoted; `""@domain` is a legitimately-empty quoted
        // local-part whose acceptance is decided later by rejectEmptyQuotedLocalPart.
        $empty = $ctx->original_address === '' || $this->isEmptyElement($ctx);
        if (!$ctx->invalid && !count($emailAddresses) && ($empty || (!$multiple && $ctx->local_part_parsed === '' && !$ctx->local_part_quoted))) {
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
        } elseif (!$empty && $this->addAddress($emailAddresses, $ctx, $i)) {
            $reason = $success ? 'Invalid email address' : 'Invalid email addresses';
            $success = false;
        }
        if ($multiple) {
            return ['success' => $success, 'reason' => $reason, 'email_addresses' => $emailAddresses];
        } else {
            return $emailAddresses[0];
        }
    }

    /**
     * Whether only comments were read: an empty list element (RFC 5322 §4.4
     * obs-mbox-list allows `[CFWS]` between commas), not an address.
     */
    private function isEmptyElement(ParseContext $ctx): bool
    {
        return !$ctx->invalid && self::STATE_START === $ctx->subState
            && !$ctx->name_has_word && !$ctx->local_part_quoted
            && $ctx->address_temp === '' && $ctx->quote_temp === '';
    }

    /** Whether the CR or LF at $i belongs to a fold: CRLF before WSP (RFC 5322 §2.2.3). */
    private function isFold(ParseContext $ctx, int $i): bool
    {
        if (!$ctx->allowFolding) {
            return false;
        }
        $cr = "\n" === $ctx->chars[$i] ? $i - 1 : $i;

        return "\r" === ($ctx->chars[$cr] ?? '') && "\n" === ($ctx->chars[$cr + 1] ?? '')
            && in_array($ctx->chars[$cr + 2] ?? '', [' ', "\t"], true);
    }

    /**
     * Whether the '[' before $i opens a domain-literal: "[" *([FWS] dtext) [FWS] "]",
     * where dtext has no '[' or '\' (RFC 5322 §3.4.1). Otherwise the '[' is a stray.
     */
    private function literalCloses(ParseContext $ctx, int $i): bool
    {
        if (!$ctx->multiple || $ctx->options->separatorEndsDomainLiteral) {
            return true; // no lookahead needed
        }
        for (; $i < $ctx->len; ++$i) {
            switch ($ctx->chars[$i]) {
                case ']':
                    return true;
                case '[':
                case '\\':
                    return false;
                case "\r":
                case "\n":
                    if (!$this->isFold($ctx, $i)) {
                        return false;
                    }
            }
        }

        return false;
    }

    /** Leave a bad address, remembering the quoted-string, comment or literal the error sits in. */
    private function enterSkipAhead(ParseContext $ctx, string $curChar, int $i): void
    {
        $inQuote = false;
        $inLiteral = false;
        $commentLevel = 0;
        switch ($ctx->state) {
            case self::STATE_QUOTE:
                $inQuote = true;

                break;
            case self::STATE_COMMENT:
                $commentLevel = $ctx->commentNestLevel;

                break;
            case self::STATE_SQUARE_BRACKET:
                $inLiteral = true;

                break;
            case self::STATE_ADDRESS:
                // $curChar is the error, and may itself open one.
                $inQuote = '"' === $curChar;
                $inLiteral = '[' === $curChar;

                break;
            case self::STATE_OBS_ROUTE:
                $commentLevel = $ctx->commentNestLevel;
                $inLiteral = $ctx->route_in_literal;
                $inQuote = '"' === $curChar && 0 === $commentLevel && !$inLiteral;

                break;
        }

        $ctx->skip_quote = $inQuote;
        $ctx->skip_comment_level = $commentLevel;
        $ctx->skip_literal = $inLiteral && $this->literalCloses($ctx, $i + 1);
        $ctx->skip_escaped = false;
        $ctx->state = self::STATE_SKIP_AHEAD;
    }

    /**
     * STATE_SKIP_AHEAD: a bad address was seen; discard characters until the next
     * separator, then let the main loop transition to STATE_END_ADDRESS. A
     * separator inside a quoted-string or comment is content (RFC 5322 §3.2.2, §3.2.4).
     * Consumes the whole stretch in one call.
     *
     * @return int Index of the last character consumed
     */
    private function handleStateSkipAhead(ParseContext $ctx, int $i): int
    {
        $start = $i;
        $end = $ctx->len;
        for (; $i < $ctx->len; ++$i) {
            $curChar = $ctx->chars[$i];
            if ($ctx->skip_escaped) {
                $ctx->skip_escaped = false;
            } elseif ($ctx->skip_quote || $ctx->skip_comment_level > 0) {
                if ('\\' === $curChar) {
                    $ctx->skip_escaped = true;
                } elseif ($ctx->skip_quote) {
                    $ctx->skip_quote = '"' !== $curChar;
                } elseif ('(' === $curChar) {
                    ++$ctx->skip_comment_level;
                } elseif (')' === $curChar) {
                    --$ctx->skip_comment_level;
                }
            } elseif ('"' === $curChar && !$ctx->skip_literal) {
                $ctx->skip_quote = true;
            } elseif ('(' === $curChar && !$ctx->skip_literal) {
                $ctx->skip_comment_level = 1;
            } elseif ('[' === $curChar || ']' === $curChar) {
                // `"` and `(` are plain dtext in a domain literal (RFC 5322 §3.4.1).
                $ctx->skip_literal = '[' === $curChar && $this->literalCloses($ctx, $i + 1);
            } elseif ($ctx->multiple && (!$ctx->skip_literal || $ctx->options->separatorEndsDomainLiteral) && (isset($ctx->separators[$curChar])
                || ($ctx->useWhitespaceAsSeparator && isset($ctx->allowedWhitespace[$curChar])))) {
                $ctx->state = self::STATE_END_ADDRESS;
                $end = $i;

                break;
            }
        }
        $ctx->original_address .= implode('', array_slice($ctx->chars, $start, $end - $start));

        return min($i, $ctx->len - 1);
    }

    /**
     * STATE_TRIM: skip leading whitespace and detect a leading quote/comment.
     *
     * @return bool true when the character is ordinary and parsing should fall
     *              through to STATE_ADDRESS; false when it was consumed here
     */
    private function handleStateTrim(ParseContext $ctx, string $curChar): bool
    {
        // An empty list element (`a@b,,c@d`) is allowed by RFC 5322 §4.4.
        if (isset($ctx->allowedWhitespace[$curChar]) || ($ctx->multiple && isset($ctx->separators[$curChar]))) {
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
            // Before '<' the words may be a display name (§3.2.5 1*word), so the
            // verdict waits for '@'.
            if ('"' === $curChar || $curChar > "\x7f" || isset(self::ATEXT[$curChar])) {
                $ctx->atext_after_quote = true;
                if (self::STATE_START !== $ctx->subState) {
                    $this->rejectAtextAfterQuote($ctx);
                }
            }
        }

        if ($ctx->comment_after_local_atext) {
            $ctx->comment_after_local_atext = false;
            if (self::STATE_START === $ctx->subState && '<' !== $curChar && !isset(self::WHITESPACE[$curChar])) {
                // In a phrase the comment separates two words.
                $ctx->temp_gaps[strlen($ctx->address_temp) + strlen($ctx->quote_temp)] = true;
            }
            // atext or a second quoted-string resuming the word after a comment.
            // Defer the verdict: it is only an error if this turns out to be an
            // addr-spec local part (resolved at '@'); in a display-name phrase
            // "word CFWS word" is legal and is cleared at '<'.
            if ('"' === $curChar || $curChar > "\x7f" || isset(self::ATEXT[$curChar])) {
                $ctx->local_atom_split_by_comment = true;
            }
        }

        if ($ctx->name_line_break && '(' !== $curChar && !isset(self::WHITESPACE[$curChar])) {
            $ctx->name_line_break = false;
            if (!isset($ctx->separators[$curChar]) && !in_array($curChar, ['<', '@', '.'], true)) {
                // A bare CR or LF cannot join two words (RFC 5322 §2.2), comment or not.
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Line break in display name';
                $ctx->invalid_reason_code = Err::InvalidDisplayNamePhrase();

                return;
            }
        }

        if ($ctx->comment_after_domain_atext) {
            $ctx->comment_after_domain_atext = false;
            // RFC 5322 §3.2.3: CFWS surrounds an atom, never splits it. Joining the
            // halves would name another domain (`a@goo(c)gle.com`).
            if ($curChar > "\x7f" || isset(self::ATEXT[$curChar])) {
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
            } elseif ($ctx->multiple && $this->isEmptyElement($ctx)) {
                $ctx->state = self::STATE_END_ADDRESS;

                return;
            } else {
                $ctx->invalid = true;
                if ($ctx->multiple || ($i + 5) >= $ctx->len) {
                    $ctx->invalid_reason = 'Misplaced separator or missing "@" symbol';
                    $ctx->invalid_reason_code = Err::MisplacedSeparator();
                    if ($ctx->multiple) {
                        // This separator ends the bad element; the next one starts here.
                        $ctx->state = self::STATE_END_ADDRESS;
                    }
                } else {
                    $ctx->invalid_reason = 'Separator not permitted - only one email address allowed';
                    $ctx->invalid_reason_code = Err::SeparatorNotPermitted();
                }
            }
        } elseif (isset(self::ATEXT[$curChar])) {
            $ctx->local_after_dot = false;
            // atext (RFC 5322 §3.2.3) — the per-character hot path; inlined to keep
            // one call per character. Appends to the local-part, display name,
            // domain or pending word per the sub-state.
            if (isset($ctx->bannedChars[$curChar])) {
                $ctx->invalid = true;
                $ctx->invalid_reason = "This character is not allowed in email addresses submitted (please put in quotes if needed): '{$curChar}'";
                $ctx->invalid_reason_code = Err::CharacterNotAllowed();
            } elseif (('/' == $curChar || '|' == $curChar) &&
            $ctx->local_part_parsed === '' && $ctx->address_temp === '' && !$ctx->local_part_quoted &&
            (self::STATE_LOCAL_PART == $ctx->subState || (self::STATE_START == $ctx->subState && !$ctx->name_has_word))) {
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
                $ctx->local_atom_split_by_comment = false;
                $this->handleQuote($ctx);
                if (!$ctx->invalid && $ctx->name_has_control) {
                    // A bare CR or LF would break out of a header field (RFC 5322 §2.2);
                    // other controls are not atext (§3.2.3).
                    $ctx->invalid = true;
                    $ctx->invalid_reason = 'Control character in display name';
                    $ctx->invalid_reason_code = Err::InvalidDisplayNamePhrase();
                }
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
            if (('.' == $prevChar || $ctx->local_after_dot) && !$ctx->options->allowObsLocalPart) {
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
                if ($ctx->local_part_parsed === '' && !$ctx->local_part_quoted && !$ctx->options->allowObsLocalPart) {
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
                if ($ctx->address_temp === '' && !$ctx->local_part_quoted) {
                    $ctx->local_leading_dot = true;
                }
                if ($ctx->quote_temp !== '') {
                    $ctx->address_temp .= $ctx->quote_temp;
                    $ctx->address_temp_quoted = true;
                    $ctx->quote_temp = '';
                }
                if ($ctx->address_temp_quoted || $ctx->local_part_quoted) {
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
        // The end of the run is kept, so a run is scanned once, not once per character.
        if ($i >= $ctx->whitespace_run_end) {
            for ($j = $i + 1; $j < $ctx->len && isset(self::WHITESPACE[$ctx->chars[$j]]); ++$j);
            $ctx->whitespace_run_end = $j;
        }
        $lookAheadChar = $ctx->chars[$ctx->whitespace_run_end] ?? null;
        $foundComment = '(' === $lookAheadChar;

        // CFWS absorption: whitespace is legal per RFC 5322 §3.2.3 at
        // dot-atom boundaries ("[CFWS] dot-atom-text [CFWS]") and per
        // §4.4 obs-angle-addr around the angle brackets. Detect the
        // position from subState + lookahead rather than emitting a
        // WhitespaceInAddress error. In multi-address mode with
        // strictMultiWhitespace, this obsolete internal folding is instead
        // rejected per-address (whitespace still separates addresses).
        $cfwsAbsorbed = false;
        if (!$foundComment && $lookAheadChar !== null && !($ctx->multiple && $ctx->options->strictMultiWhitespace)) {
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
            } elseif (
                self::STATE_START === $ctx->subState
                && '.' === $lookAheadChar
                && $ctx->options->allowObsLocalPart
                && (' ' === $curChar || "\t" === $curChar || $this->isFold($ctx, $i))
                && ($ctx->address_temp !== '' || $ctx->local_part_quoted)
            ) {
                // RFC 5322 §4.4 obs-local-part = word *("." word), CFWS around each word.
                $cfwsAbsorbed = true;
            }
        }

        if ($cfwsAbsorbed) {
            // Silently skip the whitespace character; state unchanged.
        } elseif ($foundComment) {
            if (self::STATE_DOMAIN == $ctx->subState && $ctx->domain === '' && $ctx->ip === ''
                && !($ctx->multiple && $ctx->options->strictMultiWhitespace)) {
                // Leading CFWS of the domain: "local@ (comment)domain".
            } elseif (self::STATE_DOMAIN == $ctx->subState) {
                $ctx->subState = self::STATE_AFTER_DOMAIN;
            } elseif (self::STATE_LOCAL_PART == $ctx->subState && $ctx->multiple && $ctx->options->strictMultiWhitespace) {
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Email address contains whitespace';
                $ctx->invalid_reason_code = Err::WhitespaceInAddress();
            }
            // Otherwise CFWS next to a local-part word (`<a (c)@b>`); the comment
            // handler flags text that resumes the word after it.
            if (self::STATE_START === $ctx->subState && ("\r" === $curChar || "\n" === $curChar) && !$this->isFold($ctx, $i)
                && ($ctx->name_has_word || $ctx->local_part_quoted || $ctx->address_temp . $ctx->quote_temp !== '')) {
                $ctx->name_line_break = true;
            }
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
            } elseif (self::STATE_DOMAIN == $ctx->subState || self::STATE_AFTER_DOMAIN == $ctx->subState) {
                // CFWS ends the domain; it never joins two atoms (RFC 5322 §3.2.3).
                $ctx->subState = self::STATE_AFTER_DOMAIN;
            } else {
                // Display-name phrase: absorb into name_parsed.
                $this->handleQuote($ctx);
                if (("\r" === $curChar || "\n" === $curChar)
                    && ('<' === $lookAheadChar || null === $lookAheadChar || !$ctx->name_has_word || $this->isFold($ctx, $i))) {
                    // Line ending before '<', or a fold: only its WSP counts (§2.2.3).
                } elseif ("\r" === $curChar || "\n" === $curChar) {
                    $ctx->invalid = true;
                    $ctx->invalid_reason = 'Line break in display name';
                    $ctx->invalid_reason_code = Err::InvalidDisplayNamePhrase();
                    if ($ctx->multiple && $ctx->useWhitespaceAsSeparator) {
                        $ctx->state = self::STATE_END_ADDRESS;

                        return true;
                    }
                } elseif ($ctx->name_parsed !== '') {
                    $ctx->name_parsed .= $curChar;
                }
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
        } elseif ($ctx->atext_after_quote) {
            $this->rejectAtextAfterQuote($ctx);
        } elseif (!$hasQuotedWord && $ctx->address_temp !== '' && in_array($ctx->address_temp[0], ['/', '|'], true)) {
            $ctx->invalid = true;
            $ctx->invalid_reason = "This character is not allowed at the beginning of an email address (please put in quotes if needed): '{$ctx->address_temp[0]}'";
            $ctx->invalid_reason_code = Err::InvalidCharacterAtStart();
        } elseif (null !== $ctx->special_char_in_substate) {
            $ctx->invalid = true;
            $ctx->invalid_reason = "Invalid character found in email address local part: '{$ctx->special_char_in_substate}'";
            $ctx->invalid_reason_code = Err::InvalidCharacterInLocalPart();
        } elseif ($ctx->atom_before_quote) {
            $ctx->invalid = true;
            $ctx->invalid_reason = 'A quoted string in the local part must start it or follow a dot — text cannot immediately precede it';
            $ctx->invalid_reason_code = Err::MisplacedQuote();
        } elseif ($hasQuotedWord && !$ctx->options->allowObsLocalPart && $ctx->local_leading_dot) {
            $ctx->invalid = true;
            $ctx->invalid_reason = "Email address can not start with '.'";
            $ctx->invalid_reason_code = Err::LeadingDot();
        } elseif ($hasQuotedWord && !$ctx->options->allowObsLocalPart && $ctx->options->rejectC0Controls && $ctx->local_after_dot) {
            // Same split as validateLocalPart(): trailing dots stay legal in the
            // legacy (non-dot-atom) configuration for v2.x compatibility.
            $ctx->invalid = true;
            $ctx->invalid_reason = "Email address can not end with '.' before the '@'";
            $ctx->invalid_reason_code = Err::LocalPartContainsInvalidChars();
        } elseif ($ctx->local_mixed_words && $ctx->options->validateQuotedContent && !$ctx->options->allowObsLocalPart) {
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
            $ctx->options->allowObsRoute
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
                $ctx->local_part_quoted = $hasQuotedWord;
                $ctx->address_temp_quoted = false;
                $ctx->address_temp_period = 0;
            }
        }
    }

    private function rejectAtextAfterQuote(ParseContext $ctx): void
    {
        $ctx->invalid = true;
        $ctx->invalid_reason = 'A quoted string in the local part must be followed by a dot, "@", or the end — text or a second quote cannot immediately follow it';
        $ctx->invalid_reason_code = Err::AtextAfterQuotedString();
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
            if ($ctx->subState === self::STATE_START) {
                $ctx->name_has_non_atext = true;
                if ($isUtf8) {
                    // Neither a control nor a backslash.
                } elseif ("\r" === $curChar || "\n" === $curChar || ($ctx->options->rejectC0Controls && ($curChar < ' ' || "\x7f" === $curChar))) {
                    $ctx->name_has_control = true;
                }
                if ('\\' === $curChar) {
                    $ctx->temp_backslashes[] = strlen($ctx->address_temp);
                }
            }

            if ($isUtf8 && $ctx->options->allowUtf8LocalPart) {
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
     * Whether the source route open at $i reaches its ':' or '>' (RFC 5322 §4.4).
     * A '<' or '"' outside comments and literals cannot be part of it.
     */
    private function routeCloses(ParseContext $ctx, int $i): bool
    {
        $depth = 0;
        $literal = false;
        for (; $i < $ctx->len; ++$i) {
            $c = $ctx->chars[$i];
            if ($literal) {
                $literal = ']' !== $c;
            } elseif ('(' === $c) {
                ++$depth;
            } elseif ($depth > 0) {
                if ('\\' === $c) {
                    ++$i;
                } elseif (')' === $c) {
                    --$depth;
                }
            } elseif ('[' === $c) {
                $literal = true;
            } elseif (':' === $c || '>' === $c) {
                return true;
            } elseif ('<' === $c || '"' === $c) {
                return false;
            }
        }

        return false;
    }

    /**
     * STATE_OBS_ROUTE (RFC 5322 §4.4): consume the `@host1,@host2:` source-route
     * prefix inside angle-addr. On `:` resume addr-spec parsing; an unterminated
     * route (`>` or end of input before `:`) is invalid.
     */
    private function handleStateObsRoute(ParseContext $ctx, string $curChar, int $i): void
    {
        // ':' and '>' inside a comment or literal are content.
        $inner = $ctx->commentNestLevel > 0 || $ctx->route_in_literal;
        if (!$inner && $ctx->multiple && (isset($ctx->separators[$curChar])
            || ($ctx->useWhitespaceAsSeparator && isset($ctx->allowedWhitespace[$curChar])))) {
            $ctx->route_closes = $ctx->route_closes ?? $this->routeCloses($ctx, $i);
            if (!$ctx->route_closes) {
                // Not an obs-route, so the separator is not part of one.
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Incomplete obs-route: missing colon';
                $ctx->invalid_reason_code = Err::IncompleteAddress();
                $ctx->state = self::STATE_END_ADDRESS;

                return;
            }
        }
        $ctx->original_address .= $curChar;
        if ($ctx->comment_escaped) {
            $ctx->comment_escaped = false;
        } elseif ('\\' == $curChar && $ctx->commentNestLevel > 0) {
            $ctx->comment_escaped = true;
        } elseif ('(' == $curChar && !$ctx->route_in_literal) {
            ++$ctx->commentNestLevel;
        } elseif (')' == $curChar && $ctx->commentNestLevel > 0) {
            --$ctx->commentNestLevel;
        } elseif ('[' == $curChar && !$inner) {
            $ctx->route_in_literal = true;
        } elseif (']' == $curChar && $ctx->route_in_literal) {
            $ctx->route_in_literal = false;
        }

        if ($inner) {
            $ctx->obs_route .= $curChar;
        } elseif ('"' === $curChar) {
            // RFC 5322 §4.4 obs-domain-list has no quoted-string.
            $ctx->invalid = true;
            $ctx->invalid_reason = "Invalid source route: '{$ctx->obs_route}\"'";
            $ctx->invalid_reason_code = Err::DomainInvalid();
        } elseif (':' == $curChar) {
            $ctx->state = self::STATE_ADDRESS;
            $ctx->subState = self::STATE_LOCAL_PART;
            if (!preg_match(self::OBS_DOMAIN_LIST, $ctx->obs_route)
                || (!$ctx->options->allowUtf8Domain && preg_match('/[\x80-\xFF]/', (string) preg_replace('/(\[[^\]]*+\])|(\((?:[^()\\\\]|\\\\.|(?2))*+\))/s', '$1', $ctx->obs_route)))
                || (!$ctx->allowFolding && strpbrk($ctx->obs_route, "\r\n") !== false)) {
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
     *
     * @return int Index of the last character consumed
     */
    private function handleStateQuote(ParseContext $ctx, string $curChar, int $i): int
    {
        $ctx->original_address .= $curChar;
        $escaped = $ctx->quote_escaped;
        $ctx->quote_escaped = '\\' === $curChar && !$escaped;
        if ('"' == $curChar && !$escaped) {
            // The real closing quote; `\"` is a quoted-pair (RFC 5322 §3.2.1). Record
            // that a quote was seen: an empty quoted-string leaves quote_temp empty.
            $ctx->state = self::STATE_ADDRESS;
            $ctx->local_part_quoted = true;
            $ctx->after_closing_quote = true;
            // Quoted words back to back (`"a""b"`) before '<': reopen at once, so a
            // long run of quotes costs one step. '@' settles whether it is an error.
            while (self::STATE_START === $ctx->subState && '"' === ($ctx->chars[$i + 1] ?? '') && !isset($ctx->separators['"'])) {
                $ctx->original_address .= '"';
                $ctx->atext_after_quote = true;
                ++$i;
                if ('"' !== ($ctx->chars[$i + 1] ?? '')) {
                    $ctx->state = self::STATE_QUOTE;
                    $ctx->after_closing_quote = false;

                    break;
                }
                $ctx->original_address .= '"';
                ++$i;
            }
        } elseif (!$escaped && ("\r" === $curChar || "\n" === $curChar) && $this->isFold($ctx, $i)) {
            // Folding is not content (RFC 5322 §2.2.3, §3.2.4).
        } elseif ($ctx->options->rejectC0Controls && 1 === strlen($curChar) && "\t" !== $curChar && (ord($curChar) < 32 || "\x7f" === $curChar)) {
            // qtext (RFC 5322 §3.2.4) excludes C0 controls; a bare CR or LF
            // inside a quoted-string is not valid (only a CRLF fold with WSP is).
            $ctx->invalid = true;
            $ctx->invalid_reason = 'Control character in quoted string';
            $ctx->invalid_reason_code = Err::InvalidCharInQuotedString();
        } else {
            $ctx->quote_temp .= $curChar;
        }

        return $i;
    }

    /**
     * STATE_COMMENT (RFC 5322 §3.2.2): accumulate comment text, tracking nesting
     * and quoted-pairs, and on close flag a comment that split a local-part atom.
     */
    private function handleStateComment(ParseContext $ctx, string $curChar, int $i): void
    {
        $ctx->original_address .= $curChar;
        if (!$ctx->comment_escaped && ("\r" === $curChar || "\n" === $curChar) && $this->isFold($ctx, $i)) {
            // Folding is not content (RFC 5322 §2.2.3, §3.2.2).
        } elseif ($ctx->options->rejectC0Controls && 1 === strlen($curChar) && "\t" !== $curChar && (ord($curChar) < 32 || "\x7f" === $curChar)) {
            // ctext (RFC 5322 §3.2.3) excludes C0 controls; a bare CR or LF
            // inside a comment is not part of valid folding. Checked before the
            // quoted-pair target: a backslash does not make a control legal.
            $ctx->invalid = true;
            $ctx->invalid_reason = 'Control character in comment';
            $ctx->invalid_reason_code = Err::ControlCharInComment();
        } elseif ($ctx->options->rejectC1Controls && preg_match('/[\x{0080}-\x{009F}]/u', $curChar)) {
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
                    // `a.(c)b` splits no atom (§4.4: CFWS around each word).
                    $ctx->comment_after_local_atext = !$ctx->local_after_dot;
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
        $word = $ctx->address_temp . $ctx->quote_temp;
        $quoted = $ctx->local_part_quoted || $ctx->address_temp_quoted;
        if ($word === '' && !$quoted) {
            return;
        }
        $ctx->name_has_word = true;
        $ctx->name_has_quoted = $ctx->name_has_quoted || $quoted;
        $ctx->name_quoted = $quoted;

        if ($ctx->address_temp_period > 0) {
            $ctx->invalid = true;
            $ctx->invalid_reason = 'Periods within the display name of an email address must appear in quotes, such as "John Q. Public" <john@qpublic.com> according to RFC 5322';
            $ctx->invalid_reason_code = Err::UnquotedPeriodInDisplayName();
        }

        if ($ctx->temp_gaps === [] && $ctx->temp_backslashes === []) {
            $ctx->name_parsed .= $word;
        } else {
            $this->appendNameWord($ctx, $word);
        }

        $ctx->address_temp = '';
        $ctx->quote_temp = '';
        $ctx->address_temp_quoted = false;
        $ctx->local_part_quoted = false;
        $ctx->atext_after_quote = false;
        $ctx->atom_before_quote = false;
        $ctx->local_leading_dot = false;
        $ctx->local_mixed_words = false;
        $ctx->local_after_dot = false;
    }

    /** Appends a word that holds comments or unquoted backslashes to the name. */
    private function appendNameWord(ParseContext $ctx, string $word): void
    {
        // Piecewise: a space where a comment stood between words, and the
        // position of each unquoted backslash (see displayName()).
        $from = 0;
        foreach (array_merge(array_keys($ctx->temp_gaps), [strlen($word)]) as $to) {
            foreach ($ctx->temp_backslashes as $at) {
                if ($at >= $from && $at < $to) {
                    $ctx->name_backslashes[] = strlen($ctx->name_parsed) + $at - $from;
                }
            }
            $ctx->name_parsed .= substr($word, $from, $to - $from);
            if ($to < strlen($word) && $to > $from) {
                $ctx->name_parsed .= ' ';
            }
            $from = $to;
        }
        $ctx->temp_gaps = [];
        $ctx->temp_backslashes = [];
    }

    /**
     * Settles name_parsed / name_quoted. One quoted word makes the whole name a
     * quoted-string, unless the text is a plain atext phrase (RFC 5322 §3.2.5)
     * ending in an unquoted word, which keeps its unquoted form.
     */
    private function finishDisplayName(ParseContext $ctx): void
    {
        if ($ctx->name_parsed === '') {
            return;
        }
        $name = rtrim($ctx->name_parsed);
        if ($ctx->name_has_quoted && !$ctx->name_quoted) {
            $ctx->name_quoted = !preg_match('#^(?![/| \t])[A-Za-z0-9!\#$%&\'*+\-/=?^_`{|}~ \t]*$#D', $name);
            foreach (array_keys($ctx->bannedChars) as $char) {
                $ctx->name_quoted = $ctx->name_quoted || strpos($name, (string) $char) !== false;
            }
        }
        if ($ctx->name_quoted) {
            // An unquoted backslash is literal; inside quotes it must be escaped.
            foreach (array_reverse($ctx->name_backslashes) as $at) {
                $name = substr_replace($name, '\\', $at, 0);
            }
            // Trailing whitespace goes together with the backslash quoting it (`"a\ "`).
            while ((strlen($name) - strlen(rtrim($name, '\\'))) % 2 === 1) {
                $name = rtrim((string) substr($name, 0, -1));
            }
        }
        $ctx->name_parsed = $name;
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
            // DNS root-label dot ("example.com.", RFC 1034 §3.1 presentation form).
            // Neither RFC 5321 §4.1.2 Domain nor RFC 5322 dot-atom allows it: rejected
            // under rejectTrailingDot (the RFC presets), else stripped for leniency.
            $trailingDot = '.' === substr($ctx->domain, -1);
            if ($trailingDot && !$ctx->options->rejectTrailingDot) {
                $ctx->domain = (string) substr($ctx->domain, 0, -1);
            }
            // Checked on the mapped form: IDNA turns full-width digits and dots into ASCII.
            $mapped = $ctx->domain;
            $domainAscii = $ctx->options->allowUtf8Domain ? $this->normalizeDomainAscii($mapped) : $mapped;
            $quad = (string) $domainAscii;
            if (preg_match('/^\d+\.\d+\.\d+\.\d+$/D', $quad)) {
                $ctx->ip = $quad;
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
            } elseif ($ctx->ip !== '' && !$ctx->options->allowDomainLiteral) {
                // RFC 5321 §4.1.3 address-literal, disabled by allowDomainLiteral. A bare
                // dotted quad is stored as a literal too, so it is rejected the same way.
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Domain literal not allowed: [' . $ctx->ip . ']';
                $ctx->invalid_reason_code = Err::DomainLiteralNotAllowed();
            } elseif ($ctx->ip !== '') {
                if (filter_var($ctx->ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                    if ($ctx->options->validateIpGlobalRange && !$this->validateIpGlobalRange($ctx->ip, FILTER_FLAG_IPV4)) {
                        $ctx->invalid = true;
                        $ctx->invalid_reason = 'IP address invalid: \'' . $ctx->ip . '\' does not appear to be a valid IP address in the global range';
                        $ctx->invalid_reason_code = Err::IpNotInGlobalRange();
                    }
                } elseif (0 === stripos($ctx->ip, 'IPv6:')) {
                    // RFC 5321 §4.1.3 tag; ABNF strings are case-insensitive (RFC 5234 §2.3).
                    $tempIp = substr($ctx->ip, 5);
                    if (filter_var($tempIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                        if ($ctx->options->validateIpGlobalRange && !$this->validateIpGlobalRange($tempIp, FILTER_FLAG_IPV6)) {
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
            } elseif ($trailingDot && $ctx->options->rejectTrailingDot) {
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Domain must not end with a trailing dot';
                $ctx->invalid_reason_code = Err::TrailingDotNotAllowed();
            }
            // RFC 5321 §4.1.2 Domain is ASCII; U-labels need RFC 6531 (allowUtf8Domain).
            if (!$ctx->invalid && !$ctx->options->allowUtf8Domain && preg_match('/[\x80-\xFF]/', $ctx->domain)) {
                $ctx->invalid = true;
                $ctx->invalid_reason = "UTF-8 characters not allowed in domain: {$ctx->domain}";
                $ctx->invalid_reason_code = Err::Utf8NotAllowedInDomain();
            }
            if (!$ctx->invalid && $ctx->domain !== '') {
                // NFC-normalize internationalized domain before punycode conversion
                // RFC 6531 §3.3 / RFC 5891 §5.2: U-labels must be in NFC before IDNA processing
                if ($ctx->options->applyNfcNormalization) {
                    $nfc = $this->normalizeUtf8($ctx->domain);
                    if ($nfc !== false) {
                        $ctx->domain = $nfc;
                    }
                }

                if ($ctx->domain !== $mapped) {
                    $domainAscii = $this->normalizeDomainAscii($ctx->domain);
                }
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
        $this->finishDisplayName($ctx);
        $ctx->original_address = rtrim($ctx->original_address);
        $name = $ctx->name_quoted ? "\"{$ctx->name_parsed}\"" : $ctx->name_parsed;
        $localPart = $ctx->local_part_quoted ? "\"{$ctx->local_part_parsed}\"" : $ctx->local_part_parsed;
        $domainPart = $ctx->ip !== '' ? '['.$ctx->ip.']' : $ctx->domain;

        if (!$ctx->invalid) {
            if (0 == strlen($domainPart)) {
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Email address needs a domain after the \'@\'';
                $ctx->invalid_reason_code = Err::MissingDomain();
            }
        }

        // RFC 5322 §3.2.5 phrase validation for unquoted display names.
        // A phrase is 1*word where each word is an atom (atext + CFWS) or quoted-string.
        // Quoted words are already phrase-valid; unquoted ones must be atext. The
        // state machine already catches unquoted periods (UnquotedPeriodInDisplayName);
        // this check adds rejection of non-atext bytes such as stray UTF-8.
        if (!$ctx->invalid
            && $ctx->options->validateDisplayNamePhrase
            && $ctx->had_angle_addr
            && $ctx->name_has_non_atext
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
            && !$ctx->options->allowNameWithoutAngleAddr
            && !$ctx->had_angle_addr
            && $ctx->name_has_word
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
            if (!$ctx->invalid && $ctx->options->localPartNormalizer !== null) {
                $normalizer = $ctx->options->localPartNormalizer;
                // User code: a parse() call in it is not ours to silence.
                $depth = $this->typedDepth;
                $this->typedDepth -= $depth;

                try {
                    $normalized = $normalizer($ctx->local_part_parsed, $ctx->domain);
                } finally {
                    $this->typedDepth += $depth;
                }
                if ($normalized !== $ctx->local_part_parsed) {
                    $ctx->local_part_parsed = $normalized;
                    $localPart = $ctx->local_part_quoted
                        ? "\"{$ctx->local_part_parsed}\""
                        : $ctx->local_part_parsed;
                }
            }
        }

        // FQDN check
        if (!$ctx->invalid && $ctx->options->requireFqdn && $ctx->domain !== '') {
            $dotPos = strpos($ctx->domain, '.');
            if ($dotPos === false || $dotPos === 0 || $dotPos === strlen($ctx->domain) - 1) {
                $ctx->invalid = true;
                $ctx->invalid_reason = 'Domain must be a fully-qualified domain name';
                $ctx->invalid_reason_code = Err::FqdnRequired();
            }
        }

        // RFC 5321 §4.5.3.1: all limits are in octets (bytes), not characters.
        // For quoted local-parts the wire form adds 2 DQUOTE bytes to the length.
        if (!$ctx->invalid && $ctx->options->enforceLengthLimits) {
            $limits = $ctx->options->getLengthLimits();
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
                        'domain_ascii' => $ctx->options->includeDomainAscii ? ($ctx->domain_ascii ?? null) : null,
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
            $properAddress = $emailAddrDef['name'] !== '' ? "{$emailAddrDef['name']} <{$emailAddrDef['local_part']}@{$emailAddrDef['domain_part']}>" : $emailAddrDef['simple_address'];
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

            // RFC 6532 §3.1 NFC. A letter that composed with a mark after it is no
            // longer a legal quoted-pair target (§3.2.1 VCHAR), so drop that backslash.
            $normalized = null;
            if ($opts->applyNfcNormalization && $hasUtf8) {
                $nfc = $this->normalizeUtf8($localPart);
                if ($nfc === false) {
                    return ['valid' => false, 'reason' => 'Local part cannot be NFC normalized', 'code' => Err::LocalPartCannotBeNormalized(), 'normalized' => null];
                }
                $nfc = (string) preg_replace_callback(
                    '/\\\\(.)/su',
                    static function (array $m): string {
                        return strlen($m[1]) > 1 ? $m[1] : $m[0];
                    },
                    $nfc
                );
                $normalized = $nfc !== $localPart ? $nfc : null;
            }

            return ['valid' => true, 'reason' => null, 'code' => null, 'normalized' => $normalized];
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
        // RFC 6531 §3.3 extends atext with UTF8-non-ascii; spaces, controls and
        // invisible formatting characters are refused unquoted all the same.
        if ($hasUtf8 && preg_match(ParseContext::UTF8_NOT_ATEXT, $localPart)) {
            return ['valid' => false, 'reason' => 'Local part contains invalid characters', 'code' => Err::LocalPartContainsInvalidChars(), 'normalized' => null];
        }
        if ($opts->allowUtf8LocalPart) {
            $dotAtomPattern = "/^[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~\\x{80}-\\x{10FFFF}]+(?:\\.[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~\\x{80}-\\x{10FFFF}]+)*$/uD";
        } else {
            $dotAtomPattern = "/^[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~]+(?:\\.[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~]+)*$/D";
        }

        if ($opts->allowObsLocalPart) {
            // obs-local-part (RFC 5322 §4.4): dots permitted anywhere — leading, trailing, consecutive
            $pattern = $opts->allowUtf8LocalPart
                ? "/^[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~.\\x{80}-\\x{10FFFF}]+$/uD"
                : "/^[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~.]+$/D";
        } elseif ($opts->rejectC0Controls) {
            // dot-atom-text (RFC 5322 §3.2.3): 1*atext *("." 1*atext) — no leading, trailing, or consecutive dots
            $pattern = $dotAtomPattern;
        } else {
            // Legacy/non-strict: the state machine already rejects leading/consecutive dots;
            // trailing dots are permitted here for backward compatibility with v2.x.
            if ($opts->allowUtf8LocalPart) {
                $pattern = "/^[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~\\x{80}-\\x{10FFFF}]+(?:\\.[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~\\x{80}-\\x{10FFFF}]+)*\\.?$/uD";
            } else {
                $pattern = "/^[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~]+(?:\\.[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~]+)*\\.?$/D";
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
                if (!preg_match('/^[a-zA-Z0-9\-]+$/D', $part)) {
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
