<?php

namespace Email;

use Email\ParseErrorCode as Err;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;

/**
 * Class Parse.
 */
class Parse implements LoggerAwareInterface
{
    // The state-machine states are the {@see ParserState} enum (formerly
    // Parse::STATE_* constants).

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

    /** A byte outside ASCII. */
    private const NON_ASCII = '/[\x80-\xFF]/';

    /** C1 controls (RFC 6532 §3.1). */
    private const C1_CONTROL = '/[\x{0080}-\x{009F}]/u';

    /** C0 controls and DEL, except HTAB (RFC 5234 CTL). */
    private const C0_CONTROLS = [
        "\x00" => true, "\x01" => true, "\x02" => true, "\x03" => true, "\x04" => true, "\x05" => true, "\x06" => true, "\x07" => true,
        "\x08" => true, "\x0a" => true, "\x0b" => true, "\x0c" => true, "\x0d" => true, "\x0e" => true, "\x0f" => true, "\x10" => true,
        "\x11" => true, "\x12" => true, "\x13" => true, "\x14" => true, "\x15" => true, "\x16" => true, "\x17" => true, "\x18" => true,
        "\x19" => true, "\x1a" => true, "\x1b" => true, "\x1c" => true, "\x1d" => true, "\x1e" => true, "\x1f" => true, "\x7f" => true,
    ];

    /** What starts or ends a stretch in which a separator is content. */
    private const SKIP_OPENERS = ['"' => true, '(' => true, '[' => true, ']' => true];

    private const COMMENT_NESTING = ['(' => 1, ')' => -1];

    /** What means the same anywhere in a source route: atext, and what joins its domains (RFC 5322 §4.4). */
    private const ROUTE_TEXT = self::ATEXT + ['.' => true, '@' => true, ',' => true];

    /** The full set of whitespace characters, as a lookup map (RFC 5234 WSP + CR/LF). */
    private const WHITESPACE = [' ' => true, "\t" => true, "\r" => true, "\n" => true];

    /**
     * @var ?Parse
     */
    protected static ?Parse $instance = null;

    /**
     * @var ?LoggerInterface
     */
    protected ?LoggerInterface $logger = null;

    /**
     * @var ParseOptions
     */
    protected ParseOptions $options;

    /** Lazily-created intl Spoofchecker, reused across a batch (see detectConfusableDomain). */
    private ?\Spoofchecker $spoofchecker = null;

    /**
     * Return a shared singleton instance configured with default options.
     *
     * @deprecated 3.10 Prefer explicit instantiation — `new Parse($logger, $options)`.
     *             The singleton carries process-global state and cannot take custom
     *             options; it will be removed in 5.0.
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
    }

    /**
     * Inject a PSR-3 logger post-construction, per {@see LoggerAwareInterface}.
     * (A logger may also be passed to the constructor.)
     */
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * @deprecated 3.10 Pass options to the constructor; a parser's configuration
     *             should not change for the life of the instance. Removed in 5.0.
     */
    public function setOptions(ParseOptions $options): Parse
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
    protected function log(mixed $level, string $message): void
    {
        $this->logger?->log($level, $message);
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
        if (str_contains($ip, ':') && str_contains($ip, '.') && ($packed = inet_pton($ip)) !== false) {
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

        // PHP 8.1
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
     * Parses a list of 1 to n email addresses separated by space or comma.
     *
     * @deprecated 3.10 Use {@see parseSingle()} for one address or
     *             {@see parseMultiple()} for a list — both return typed value
     *             objects (or {@see parseStream()} for large batches). This
     *             polymorphic array-returning method is retained for backward
     *             compatibility and will be removed in 5.0.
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
    public function parse(string $emails, bool $multiple = true, string $encoding = 'UTF-8'): array
    {
        trigger_deprecation('mmucklo/email-parse', '3.10', 'Parse::parse() is deprecated, use parseSingle()/parseMultiple() (or parseStream()) and ->toArray() if you need the array shape. It is removed in 5.0.');

        return $this->parseInternal($emails, $multiple, $encoding);
    }

    /**
     * Parse a single email address and return a typed {@see ParsedEmailAddress}
     * value object with IDE autocomplete and static-analysis-friendly fields.
     */
    public function parseSingle(string $email, string $encoding = 'UTF-8'): ParsedEmailAddress
    {
        return ParsedEmailAddress::fromArray($this->parseInternal($email, false, $encoding));
    }

    /**
     * Parse a list of email addresses and return a typed {@see ParseResult}.
     *
     * Separator handling and per-address rules are configured via
     * {@see ParseOptions}.
     */
    public function parseMultiple(string $emails, string $encoding = 'UTF-8'): ParseResult
    {
        /** @var array{success: bool, reason: ?string, email_addresses: array<int, array<string, mixed>>} $raw */
        $raw = $this->parseInternal($emails, true, $encoding);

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
    public function parseStream(iterable $input, string $encoding = 'UTF-8'): \Generator
    {
        foreach ($input as $emails) {
            $result = $this->parseInternal((string) $emails, true, $encoding);
            foreach ($result['email_addresses'] as $address) {
                yield ParsedEmailAddress::fromArray($address);
            }
        }
    }

    /**
     * Core parser shared by parseSingle()/parseMultiple()/parseStream() and the
     * deprecated {@see parse()} shim. Returns the raw array documented on parse():
     * the multi-address envelope when $multiple is true, or a single-address hash
     * otherwise.
     *
     * @return array<string, mixed>
     */
    private function parseInternal(string $emails, bool $multiple, string $encoding): array
    {
        // A truncated UTF-8 sequence must not take the delimiter after it along, so
        // malformed input is split with every stray byte on its own.
        $malformed = $this->isMalformed($emails, $encoding);
        $chars = $this->splitCharacters($emails, $encoding, $malformed);
        $ctx = $this->createContext($emails, $multiple, $chars);
        $len = $ctx->len;

        $emailAddresses = [];
        $invalidCount = 0;
        $curChar = '';
        for ($i = 0; $i < $len; ++$i) {
            $prevChar = $curChar;
            $curChar = $chars[$i];

            if ($malformed && ParserState::SKIP_AHEAD !== $ctx->state && $curChar > "\x7f" && 1 === strlen($curChar)) {
                // RFC 3629 §3 / RFC 6532 §3.1: not UTF-8.
                $ctx->originalAddress .= $curChar;
                $ctx->fail('Invalid UTF-8 encoding', Err::InvalidUtf8Encoding);
                $this->enterSkipAhead($ctx, $curChar, $i);

                continue;
            }

            $i = ParserState::ADDRESS === $ctx->state
                ? $this->handleStateAddress($ctx, $curChar, $prevChar, $i)
                : $this->handleOtherState($ctx, $curChar, $i);
            $curChar = $chars[$i];

            if (ParserState::END_ADDRESS === $ctx->state) {
                $invalidCount += $this->addElement($emailAddresses, $ctx, $i);
                if (!$multiple) {
                    // Text after the address is ignored.
                    return $emailAddresses[0];
                }
                $ctx->resetAddress(ParserState::TRIM, ParserState::START);
            }

            if ($ctx->invalid && ParserState::SKIP_AHEAD !== $ctx->state) {
                $this->skipInvalid($ctx, $curChar, $i);
            }
        }

        return $this->finishInput($emailAddresses, $ctx, $i, $invalidCount);
    }

    private function isMalformed(string $emails, string $encoding): bool
    {
        return in_array(strtoupper($encoding), ['UTF-8', 'UTF8'], true) && !mb_check_encoding($emails, 'UTF-8');
    }

    /**
     * @param array<int, array<string, mixed>> $emailAddresses
     *
     * @return int 1 for an invalid address, else 0
     */
    private function addElement(array &$emailAddresses, ParseContext $ctx, int $i): int
    {
        if ($ctx->originalAddress === '' || $this->isEmptyElement($ctx)) {
            return 0;
        }

        return $this->addAddress($emailAddresses, $ctx, $i) ? 1 : 0;
    }

    /**
     * Called once per bad address: the message holds the whole input, so building it
     * for every remaining character would be O(n^2).
     */
    private function skipInvalid(ParseContext $ctx, string $curChar, int $i): void
    {
        $this->log('debug', "Email\\Parse->parse - invalid - {$ctx->invalidReason}\n\$ctx->originalAddress {$ctx->originalAddress}\n\$emails: {$ctx->emails}");
        $this->enterSkipAhead($ctx, $curChar, $i);
    }

    /** @return array<int, string> */
    private function splitCharacters(string $emails, string $encoding, bool $malformed): array
    {
        if (!$malformed) {
            return mb_str_split($emails, 1, $encoding);
        }
        preg_match_all(self::UTF8_CHAR, $emails, $matches);

        return $matches[0];
    }

    /**
     * A new context per parse, never an instance property, so that a
     * localPartNormalizer callback can use this parser.
     *
     * @param array<int, string> $chars
     */
    private function createContext(string $emails, bool $multiple, array $chars): ParseContext
    {
        // In single-address mode CR and LF are not trimmed — a lone addr-spec has no
        // line endings — unless trimSingleAddressWhitespace allows it.
        $allowedWhitespace = $this->options->allowedWhitespace;
        if (!$multiple && !$this->options->trimSingleAddressWhitespace) {
            unset($allowedWhitespace["\r"], $allowedWhitespace["\n"]);
        }

        return new ParseContext(
            ParserState::TRIM,
            ParserState::START,
            $chars,
            count($chars),
            $multiple,
            $emails,
            $this->options->separators,
            $this->options->bannedChars,
            $this->options->useWhitespaceAsSeparator,
            $allowedWhitespace,
            isset($allowedWhitespace["\r"], $allowedWhitespace["\n"]),
            $this->options,
        );
    }

    /**
     * Hands the character to the handler of any state but ParserState::ADDRESS.
     *
     * @return int offset of the last character consumed
     */
    private function handleOtherState(ParseContext $ctx, string $curChar, int $i): int
    {
        switch ($ctx->state) {
            case ParserState::SKIP_AHEAD:
                return $this->handleStateSkipAhead($ctx, $i);
            case ParserState::TRIM:
                return $this->handleStateTrim($ctx, $curChar) ? $this->handleStateAddress($ctx, $curChar, '', $i) : $i;
            case ParserState::SQUARE_BRACKET:
                $this->handleStateSquareBracket($ctx, $curChar);

                break;
            case ParserState::OBS_ROUTE:
                return $this->handleStateObsRoute($ctx, $curChar, $i);
            case ParserState::QUOTE:
                return $this->handleStateQuote($ctx, $curChar, $i);
            case ParserState::COMMENT:
                return $this->handleStateComment($ctx, $curChar, $i);
                // @codeCoverageIgnoreStart
            default:
                // Defensive: the other ParserState cases are sub-states that belong in
                // $ctx->subState. Fail the address rather than loop silently.
                $ctx->originalAddress .= $curChar;
                $ctx->fail('Error during parsing', Err::ParseError);
                $this->log('error', "Email\\Parse->parse - error during parsing - \$state: {$ctx->state->name}\n\$subState: {$ctx->subState->name}\n\$i: {$i}\n\$curChar: {$curChar}");

                break;
                // @codeCoverageIgnoreEnd
        }

        return $i;
    }

    /**
     * Adds the address the input ended in and builds the result.
     *
     * @param array<int, array<string, mixed>> $emailAddresses
     *
     * @return array<string, mixed>
     */
    private function finishInput(array $emailAddresses, ParseContext $ctx, int $i, int $invalidCount): array
    {
        $this->rejectUnfinishedAddress($ctx, $i);

        // An empty local-part only counts as "no address" when it is unquoted;
        // rejectEmptyQuotedLocalPart decides later about `""@domain`.
        $empty = $ctx->originalAddress === '' || $this->isEmptyElement($ctx);
        if (!$ctx->invalid && $emailAddresses === []
            && ($empty || (!$ctx->multiple && $ctx->localPartParsed === '' && !$ctx->localPartQuoted))) {
            if ($ctx->multiple) {
                return ['success' => false, 'reason' => 'No email addresses found', 'email_addresses' => []];
            }
            $ctx->fail('No email address found', Err::IncompleteAddress);
            $this->addAddress($emailAddresses, $ctx, $i);

            return $emailAddresses[0];
        }

        if (!$empty && $this->addAddress($emailAddresses, $ctx, $i)) {
            ++$invalidCount;
        }
        if (!$ctx->multiple) {
            return $emailAddresses[0];
        }
        $reason = $invalidCount > 1 ? 'Invalid email addresses' : 'Invalid email address';

        return ['success' => $invalidCount === 0, 'reason' => $invalidCount === 0 ? null : $reason, 'email_addresses' => $emailAddresses];
    }

    /** The input ended inside a quote, comment, domain literal or source route, or with text left over. */
    private function rejectUnfinishedAddress(ParseContext $ctx, int $i): void
    {
        if ($ctx->invalid) {
            return;
        }
        switch ($ctx->state) {
            case ParserState::QUOTE:
                $ctx->fail('No ending quote: \'"\'', Err::UnterminatedQuote);

                return;
            case ParserState::COMMENT:
                $ctx->fail('No closing parenthesis: \')\'', Err::UnterminatedComment);

                return;
            case ParserState::SQUARE_BRACKET:
                $ctx->fail('No closing square bracket: \']\'', Err::UnterminatedSquareBracket);

                return;
            case ParserState::OBS_ROUTE:
                $ctx->fail('Incomplete obs-route: missing colon before end of input', Err::IncompleteAddress);

                return;
            default:
        }
        if ($ctx->addressTemp !== '' || $ctx->quoteTemp !== '') {
            $this->log('error', "Email\\Parse->parse - corruption during parsing - leftovers:\n\$i: {$i}\n\$ctx->addressTemp: {$ctx->addressTemp}\n\$ctx->quoteTemp: {$ctx->quoteTemp}\nEmails: {$ctx->emails}");
            $ctx->fail('Incomplete address', Err::IncompleteAddress);
        }
    }

    /** Whether the '@' was read, so the text belongs to or follows the domain. */
    private function isPastAt(ParseContext $ctx): bool
    {
        return ParserState::DOMAIN === $ctx->subState || ParserState::AFTER_DOMAIN === $ctx->subState;
    }

    /** Whether '<' was read and nothing of the local part yet. An empty quoted local part (`<""@host>`) is one. */
    private function isAngleAddrStart(ParseContext $ctx): bool
    {
        return $ctx->inAngleAddr && !$ctx->localPartQuoted
            && $ctx->localPartParsed === '' && $ctx->addressTemp === '' && $ctx->quoteTemp === '';
    }

    /** Whether the character separates list entries. */
    private function endsElement(ParseContext $ctx, string $curChar): bool
    {
        return $ctx->multiple && (isset($ctx->separators[$curChar])
            || ($ctx->useWhitespaceAsSeparator && isset($ctx->allowedWhitespace[$curChar])));
    }

    /**
     * Whether only comments were read: an empty list element (RFC 5322 §4.4
     * obs-mbox-list allows `[CFWS]` between commas), not an address.
     */
    private function isEmptyElement(ParseContext $ctx): bool
    {
        return !$ctx->invalid && ParserState::START === $ctx->subState
            && !$ctx->nameHasWord && !$ctx->localPartQuoted
            && $ctx->addressTemp === '' && $ctx->quoteTemp === '';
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

                    break;
                default:
                    // dtext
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
            case ParserState::QUOTE:
                $inQuote = true;

                break;
            case ParserState::COMMENT:
                $commentLevel = $ctx->commentNestLevel;

                break;
            case ParserState::SQUARE_BRACKET:
                $inLiteral = true;

                break;
            case ParserState::ADDRESS:
                // $curChar is the error, and may itself open one.
                $inQuote = '"' === $curChar;
                $inLiteral = '[' === $curChar;

                break;
            case ParserState::OBS_ROUTE:
                $commentLevel = $ctx->commentNestLevel;
                $inLiteral = $ctx->routeInLiteral;
                $inQuote = '"' === $curChar && 0 === $commentLevel && !$inLiteral;

                break;
            default:
                // Nothing is open.
        }

        $ctx->skipQuote = $inQuote;
        $ctx->skipCommentLevel = $commentLevel;
        $ctx->skipLiteral = $inLiteral && $this->literalCloses($ctx, $i + 1);
        $ctx->skipEscaped = false;
        $ctx->state = ParserState::SKIP_AHEAD;
    }

    /**
     * ParserState::SKIP_AHEAD: a bad address was seen; discard characters until the next
     * separator, then let the main loop transition to ParserState::END_ADDRESS. A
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
            if ($ctx->skipEscaped) {
                $ctx->skipEscaped = false;
            } elseif ($ctx->skipQuote || $ctx->skipCommentLevel > 0) {
                $this->skipInside($ctx, $curChar);
            } elseif ((!isset(self::SKIP_OPENERS[$curChar]) || !$this->skipOpens($ctx, $curChar, $i))
                && $this->endsElement($ctx, $curChar) && (!$ctx->skipLiteral || $ctx->options->separatorEndsDomainLiteral)) {
                $ctx->state = ParserState::END_ADDRESS;
                $end = $i;

                break;
            }
        }
        $ctx->originalAddress .= implode('', array_slice($ctx->chars, $start, $end - $start));

        return min($i, $ctx->len - 1);
    }

    /** Skipping inside a quoted-string or comment: only its end, nesting and quoted-pairs count. */
    private function skipInside(ParseContext $ctx, string $curChar): void
    {
        if ('\\' === $curChar) {
            $ctx->skipEscaped = true;
        } elseif ($ctx->skipQuote) {
            $ctx->skipQuote = '"' !== $curChar;
        } elseif ('(' === $curChar) {
            ++$ctx->skipCommentLevel;
        } elseif (')' === $curChar) {
            --$ctx->skipCommentLevel;
        }
    }

    /** Whether the character opens a quoted-string or comment, or opens or closes a literal, while skipping. */
    private function skipOpens(ParseContext $ctx, string $curChar, int $i): bool
    {
        if ('[' === $curChar || ']' === $curChar) {
            $ctx->skipLiteral = '[' === $curChar && $this->literalCloses($ctx, $i + 1);

            return true;
        }
        if ($ctx->skipLiteral) {
            return false; // `"` and `(` are plain dtext in a domain literal (RFC 5322 §3.4.1).
        }
        $ctx->skipQuote = '"' === $curChar;
        $ctx->skipCommentLevel = '(' === $curChar ? 1 : 0;

        return true;
    }

    /**
     * ParserState::TRIM: skip leading whitespace and detect a leading quote/comment.
     *
     * @return bool true when the character is ordinary and parsing should fall
     *              through to ParserState::ADDRESS; false when it was consumed here
     */
    private function handleStateTrim(ParseContext $ctx, string $curChar): bool
    {
        // An empty list element (`a@b,,c@d`) is allowed by RFC 5322 §4.4.
        if (isset($ctx->allowedWhitespace[$curChar]) || ($ctx->multiple && isset($ctx->separators[$curChar]))) {
            return false;
        }
        $ctx->state = ParserState::ADDRESS;
        if ('"' == $curChar) {
            $ctx->originalAddress .= $curChar;
            $ctx->state = ParserState::QUOTE;

            return false;
        }
        if ('(' == $curChar) {
            $ctx->originalAddress .= $curChar;
            $ctx->state = ParserState::COMMENT;
            // A leading comment opens at nest level 1 (matches the
            // ParserState::ADDRESS entry); without this an unbalanced nested
            // comment like "((x)" would appear closed after one ")".
            $ctx->commentNestLevel = 1;

            return false;
        }

        // Non-whitespace, non-special char: fall through to ParserState::ADDRESS processing.
        return true;
    }

    /**
     * ParserState::ADDRESS: dispatch on the current character.
     *
     * @return int offset of the last character consumed
     */
    private function handleStateAddress(ParseContext $ctx, string $curChar, string $prevChar, int $i): int
    {
        if (!isset($ctx->separators[$curChar]) || !$ctx->multiple) {
            $ctx->originalAddress .= $curChar;
        }

        if ($ctx->afterClosingQuote || $ctx->commentAfterLocalAtext) {
            $this->resumeWord($ctx, $curChar);
        }
        if ($ctx->nameLineBreak && $this->isNameBroken($ctx, $curChar)) {
            $ctx->fail('Line break in display name', Err::InvalidDisplayNamePhrase);

            return $i;
        }
        if ($ctx->commentAfterDomainAtext) {
            $this->rejectSplitLabel($ctx, $curChar);
        }

        if ('(' === $curChar) {
            $ctx->state = ParserState::COMMENT;
            $ctx->commentNestLevel = 1;
        } elseif (isset($ctx->separators[$curChar])) {
            $this->handleAddressSeparator($ctx, $i);
        } elseif (isset(self::ATEXT[$curChar])) {
            return $this->handleAddressAtext($ctx, $curChar, $i);
        } elseif (isset($ctx->allowedWhitespace[$curChar])) {
            $this->handleAddressWhitespace($ctx, $curChar, $i);
        } elseif ('.' === $curChar) {
            $this->handleAddressDot($ctx, $prevChar);
        } else {
            $this->handleAddressSpecial($ctx, $curChar);
        }

        return $i;
    }

    /** The first character after a closing quote, or after a comment that followed atext or a quote. */
    private function resumeWord(ParseContext $ctx, string $curChar): void
    {
        $isWord = '"' === $curChar || $curChar > "\x7f" || isset(self::ATEXT[$curChar]);

        if ($ctx->afterClosingQuote) {
            $ctx->afterClosingQuote = false;
            // RFC 5322 §3.2.4: a quoted-string is a whole word, so no atext or second
            // quote may abut it. Before '<' the words may be a display name (§3.2.5
            // 1*word), so the verdict waits for '@'.
            if ($isWord) {
                $ctx->atextAfterQuote = true;
                if (ParserState::START !== $ctx->subState) {
                    $this->rejectAtextAfterQuote($ctx);
                }
            }
        }

        if ($ctx->commentAfterLocalAtext) {
            $ctx->commentAfterLocalAtext = false;
            if (ParserState::START === $ctx->subState && '<' !== $curChar && !isset(self::WHITESPACE[$curChar])) {
                // In a phrase the comment separates two words.
                $ctx->tempGaps[strlen($ctx->addressTemp) + strlen($ctx->quoteTemp)] = true;
            }
            // Only an error in a local part: '@' decides, '<' clears it.
            if ($isWord) {
                $ctx->localAtomSplitByComment = true;
            }
        }
    }

    /** Offset of the first character after the whitespace at $i. */
    private function endOfWhitespace(ParseContext $ctx, int $i): int
    {
        do {
            ++$i;
        } while (isset(self::WHITESPACE[$ctx->chars[$i] ?? '']));

        return $i;
    }

    /**
     * RFC 5322 §3.2.3: CFWS surrounds an atom, never splits it. Joining the halves
     * would name another domain (`a@goo(c)gle.com`).
     */
    private function rejectSplitLabel(ParseContext $ctx, string $curChar): void
    {
        $ctx->commentAfterDomainAtext = false;
        if ($curChar > "\x7f" || isset(self::ATEXT[$curChar])) {
            $ctx->fail('A comment cannot appear between characters of a domain label', Err::AtextAfterComment);
        }
    }

    /** Whether a bare CR or LF joins two words of a name (RFC 5322 §2.2), comment or not. */
    private function isNameBroken(ParseContext $ctx, string $curChar): bool
    {
        if ('(' === $curChar || isset(self::WHITESPACE[$curChar])) {
            return false; // still between the words
        }
        $ctx->nameLineBreak = false;

        return !isset($ctx->separators[$curChar]) && !in_array($curChar, ['<', '@', '.'], true);
    }

    private function handleAddressSeparator(ParseContext $ctx, int $i): void
    {
        if ($ctx->multiple) {
            // Ends this element, bad or not; the next one starts after it.
            if (!$this->isPastAt($ctx) && !$this->isEmptyElement($ctx)) {
                $ctx->fail('Misplaced separator or missing "@" symbol', Err::MisplacedSeparator);
            }
            $ctx->state = ParserState::END_ADDRESS;
        } elseif (($i + 5) >= $ctx->len) {
            $ctx->fail('Misplaced separator or missing "@" symbol', Err::MisplacedSeparator);
        } else {
            $ctx->fail('Separator not permitted - only one email address allowed', Err::SeparatorNotPermitted);
        }
    }

    /**
     * An atom (RFC 5322 §3.2.3), read to its end at once.
     *
     * @return int offset of its last character
     */
    private function handleAddressAtext(ParseContext $ctx, string $curChar, int $i): int
    {
        $ctx->localAfterDot = false;
        if (isset($ctx->bannedChars[$curChar])) {
            $ctx->fail("This character is not allowed in email addresses submitted (please put in quotes if needed): '{$curChar}'", Err::CharacterNotAllowed);

            return $i;
        }
        if (('/' === $curChar || '|' === $curChar) && $this->isAddressStart($ctx)) {
            $ctx->fail("This character is not allowed at the beginning of an email address (please put in quotes if needed): '{$curChar}'", Err::InvalidCharacterAtStart);

            return $i;
        }

        $rest = '';
        if (!$ctx->invalid) {
            // Up to a separator or a banned character.
            while (isset(self::ATEXT[$next = $ctx->chars[$i + 1] ?? '']) && !isset($ctx->separators[$next]) && !isset($ctx->bannedChars[$next])) {
                $rest .= $next;
                ++$i;
            }
            $ctx->originalAddress .= $rest;
        }
        if (ParserState::DOMAIN === $ctx->subState) {
            $ctx->domain .= $curChar . $rest;
        } elseif (ParserState::LOCAL_PART === $ctx->subState) {
            if ($ctx->quoteTemp !== '') {
                $ctx->flushQuoteToLocalPart();
            }
            $ctx->localPartParsed .= $curChar . $rest;
        } else {
            if ($ctx->quoteTemp !== '') {
                $ctx->flushQuoteToWord();
            }
            $ctx->addressTemp .= $curChar . $rest;
        }

        return $i;
    }

    private function isAddressStart(ParseContext $ctx): bool
    {
        return $ctx->localPartParsed === '' && $ctx->addressTemp === '' && !$ctx->localPartQuoted
            && (ParserState::LOCAL_PART === $ctx->subState || (ParserState::START === $ctx->subState && !$ctx->nameHasWord));
    }

    /** RFC 5322 §3.2.3 specials but the period, and everything that is neither these nor atext. */
    private function handleAddressSpecial(ParseContext $ctx, string $curChar): void
    {
        switch ($curChar) {
            case '<':
                $this->openAngleAddr($ctx);

                break;
            case '>':
                $this->closeAngleAddr($ctx);

                break;
            case '"':
                $this->openQuote($ctx);

                break;
            case '@':
                $this->handleAddressAt($ctx);

                break;
            case '[':
                $this->openDomainLiteral($ctx);

                break;
            default:
                $this->handleAddressNonAtext($ctx, $curChar);
        }
    }

    /** '<': what came before is the display name (RFC 5322 §3.4 name-addr). */
    private function openAngleAddr(ParseContext $ctx): void
    {
        // After the domain an angle-addr cannot reopen (`a@[1.2.3.4]<b@x>`).
        if (ParserState::LOCAL_PART === $ctx->subState || $this->isPastAt($ctx)) {
            $ctx->fail('Email address contains multiple opening "<" (either a typo or multiple emails that need to be separated by a comma or space)', Err::MultipleOpeningAngle);

            return;
        }
        $ctx->subState = ParserState::LOCAL_PART;
        $ctx->specialCharInSubstate = null;
        $ctx->inAngleAddr = true;
        $ctx->hadAngleAddr = true;
        // A comment between words is legal in the phrase just read.
        $ctx->localAtomSplitByComment = false;
        $this->handleQuote($ctx);
        if (!$ctx->invalid && $ctx->nameHasControl) {
            // A bare CR or LF would break out of a header field (RFC 5322 §2.2);
            // other controls are not atext (§3.2.3).
            $ctx->fail('Control character in display name', Err::InvalidDisplayNamePhrase);
        }
    }

    /** '>': only closes an angle-addr (RFC 5322 §3.4), and only after a domain or literal. */
    private function closeAngleAddr(ParseContext $ctx): void
    {
        if (!$ctx->inAngleAddr) {
            $ctx->fail("Closing '>' without an opening '<'", Err::UnmatchedClosingAngle);
        } elseif (ParserState::DOMAIN === $ctx->subState
            || (ParserState::AFTER_DOMAIN === $ctx->subState && ('' !== $ctx->domain || '' !== $ctx->ip))) {
            $ctx->subState = ParserState::AFTER_DOMAIN;
            $ctx->inAngleAddr = false;
        } else {
            $ctx->fail("Did not find domain name before a closing '>'", Err::MissingDomainBeforeClosingAngle);
        }
    }

    private function openQuote(ParseContext $ctx): void
    {
        if ($this->isPastAt($ctx)) {
            $ctx->fail('Quote \'"\' found where it shouldn\'t be', Err::MisplacedQuote);

            return;
        }
        $pending = ParserState::LOCAL_PART === $ctx->subState ? $ctx->localPartParsed : $ctx->addressTemp;
        if ($pending !== '') {
            if (str_ends_with($pending, '.')) {
                $ctx->localMixedWords = true;
            } else {
                $ctx->atomBeforeQuote = true;
            }
        }
        $ctx->localAfterDot = false;
        $ctx->state = ParserState::QUOTE;
    }

    /** '[': a domain literal is the entire domain (RFC 5322 §3.4.1). */
    private function openDomainLiteral(ParseContext $ctx): void
    {
        if (ParserState::DOMAIN !== $ctx->subState) {
            $ctx->fail("Invalid character '[' in email address", Err::InvalidOpeningBracket);
        } elseif ('' !== $ctx->domain || '' !== $ctx->ip) {
            $ctx->fail("A domain literal '[...]' must be the entire domain, not combined with other domain characters", Err::InvalidOpeningBracket);
        } else {
            $ctx->state = ParserState::SQUARE_BRACKET;
        }
    }

    /** '.': RFC 5322 §3.2.3 dot-atom; §4.4 obs-local-part also allows it anywhere. */
    private function handleAddressDot(ParseContext $ctx, string $prevChar): void
    {
        if (('.' === $prevChar || $ctx->localAfterDot) && !$ctx->options->allowObsLocalPart) {
            $ctx->fail("Email address should not contain two dots '.' in a row", Err::ConsecutiveDots);

            return;
        }
        switch ($ctx->subState) {
            case ParserState::LOCAL_PART:
                $this->handleLocalPartDot($ctx);

                break;
            case ParserState::DOMAIN:
                $ctx->domain .= '.';

                break;
            case ParserState::AFTER_DOMAIN:
                $ctx->fail("Stray period '.' found after domain of email address", Err::StrayPeriodAfterDomain);

                break;
            case ParserState::START:
                $this->handleWordDot($ctx);

                break;
            default:
                // RFC 5322 §3.4: a period is not an atext character and is not
                // valid in an unquoted display name or at the start of an address.
                $ctx->fail('Stray period found in email address.  If the period is part of a person\'s name, it must appear in double quotes - e.g. "John Q. Public". Otherwise, an email address shouldn\'t begin with a period.', Err::StrayPeriod);
        }
    }

    /** A dot in the local part of an angle-addr. */
    private function handleLocalPartDot(ParseContext $ctx): void
    {
        // The dot follows a just-closed quoted word (`"x".y`).
        $ctx->flushQuoteToLocalPart();
        if ($ctx->localPartQuoted) {
            $ctx->localMixedWords = true;
        }
        if ($ctx->localPartParsed === '' && !$ctx->localPartQuoted && !$ctx->options->allowObsLocalPart) {
            $ctx->fail("Email address can not start with '.'", Err::LeadingDot);

            return;
        }
        $ctx->localPartParsed .= '.';
        $ctx->localAfterDot = true;
    }

    /** A dot in text that is a name or a local part; '<' or '@' decides. */
    private function handleWordDot(ParseContext $ctx): void
    {
        if ($ctx->addressTemp === '' && !$ctx->localPartQuoted) {
            $ctx->localLeadingDot = true;
        }
        $ctx->flushQuoteToWord();
        if ($ctx->addressTempQuoted || $ctx->localPartQuoted) {
            $ctx->localMixedWords = true;
        }
        $ctx->addressTemp .= '.';
        $ctx->localAfterDot = true;
        ++$ctx->addressTempPeriod;
    }

    /**
     * ParserState::ADDRESS whitespace (RFC 5322 §3.2.2 CFWS). The character after the run
     * decides whether it is absorbed, ends the address, or is an error.
     */
    private function handleAddressWhitespace(ParseContext $ctx, string $curChar, int $i): void
    {
        // The end of the run is kept, so a run is scanned once, not once per character.
        if ($i >= $ctx->whitespaceRunEnd) {
            $ctx->whitespaceRunEnd = $this->endOfWhitespace($ctx, $i);
        }
        $nextChar = $ctx->chars[$ctx->whitespaceRunEnd] ?? null;

        // With strictMultiWhitespace, whitespace separates addresses and is not absorbed
        // inside one.
        $strict = $ctx->multiple && $ctx->options->strictMultiWhitespace;
        if ('(' === $nextChar) {
            $this->handleWhitespaceBeforeComment($ctx, $curChar, $i, $strict);

            return;
        }
        $absorb = null !== $nextChar && !$strict;
        switch ($ctx->subState) {
            case ParserState::DOMAIN:
            case ParserState::AFTER_DOMAIN:
                $this->handleWhitespaceInDomain($ctx, $nextChar, $i, $absorb);

                break;
            case ParserState::LOCAL_PART:
                // CFWS in "<local @domain>" and "<  local@domain>".
                if (!$absorb || ('@' !== $nextChar && !$this->isAngleAddrStart($ctx))) {
                    $ctx->fail('Email address contains whitespace', Err::WhitespaceInAddress);
                }

                break;
            default:
                if (!$absorb || ('@' !== $nextChar && '.' !== $nextChar) || !$this->isInLocalPart($ctx, $curChar, $nextChar, $i)) {
                    $this->handleWhitespaceInName($ctx, $curChar, $nextChar, $i);
                }
        }
    }

    /** Whitespace after '@'. $absorb: whether CFWS may surround the domain (RFC 5322 §3.2.3, §4.4 obs-angle-addr). */
    private function handleWhitespaceInDomain(ParseContext $ctx, ?string $nextChar, int $i, bool $absorb): void
    {
        if ($absorb && $this->isDomainStart($ctx)) {
            return; // "local@ domain"
        }
        // In "<local@domain  >" the address ends at '>', not here.
        if ($ctx->useWhitespaceAsSeparator && !($absorb && $ctx->inAngleAddr) && !$this->isDomainDelimiter($ctx, $nextChar)) {
            $this->endAddressAtWhitespace($ctx, $i);

            return;
        }
        // CFWS ends the domain; it never joins two atoms (RFC 5322 §3.2.3).
        $ctx->subState = ParserState::AFTER_DOMAIN;
    }

    /** Whether the character after the domain's whitespace ends the address itself (`<a@b >`, `a@b , c@d`). */
    private function isDomainDelimiter(ParseContext $ctx, ?string $nextChar): bool
    {
        if (null === $nextChar) {
            return false;
        }

        return ('>' === $nextChar && $ctx->inAngleAddr && ParserState::DOMAIN === $ctx->subState)
            || ($ctx->multiple && isset($ctx->separators[$nextChar]));
    }

    /**
     * Whether whitespace before '@' or '.' lies in a local part: "local @domain", or
     * RFC 5322 §4.4 obs-local-part = word *("." word) with CFWS around each word.
     */
    private function isInLocalPart(ParseContext $ctx, string $curChar, string $nextChar, int $i): bool
    {
        if (ParserState::START !== $ctx->subState || ($ctx->addressTemp === '' && !$ctx->localPartQuoted)) {
            return false;
        }

        return '@' === $nextChar
            || ($ctx->options->allowObsLocalPart && (' ' === $curChar || "\t" === $curChar || $this->isFold($ctx, $i)));
    }

    private function isDomainStart(ParseContext $ctx): bool
    {
        return ParserState::DOMAIN === $ctx->subState && $ctx->domain === '' && $ctx->ip === '';
    }

    private function isLineBreak(string $curChar): bool
    {
        return "\r" === $curChar || "\n" === $curChar;
    }

    /** The comment handler flags text that resumes the word after the comment. */
    private function handleWhitespaceBeforeComment(ParseContext $ctx, string $curChar, int $i, bool $strict): void
    {
        if (ParserState::DOMAIN === $ctx->subState) {
            if ($strict || !$this->isDomainStart($ctx)) {
                $ctx->subState = ParserState::AFTER_DOMAIN;
            }
        } elseif (ParserState::LOCAL_PART === $ctx->subState) {
            if ($strict) {
                $ctx->fail('Email address contains whitespace', Err::WhitespaceInAddress);
            }
        } elseif (ParserState::START === $ctx->subState && $this->isLineBreak($curChar) && !$this->isFold($ctx, $i)
            && ($ctx->nameHasWord || $ctx->localPartQuoted || $ctx->addressTemp . $ctx->quoteTemp !== '')) {
            $ctx->nameLineBreak = true;
        }
    }

    private function handleWhitespaceInName(ParseContext $ctx, string $curChar, ?string $nextChar, int $i): void
    {
        $this->handleQuote($ctx);
        if ("\r" !== $curChar && "\n" !== $curChar) {
            if ($ctx->nameParsed !== '') {
                $ctx->nameParsed .= $curChar;
            }

            return;
        }
        if ('<' === $nextChar || null === $nextChar || !$ctx->nameHasWord || $this->isFold($ctx, $i)) {
            return; // Line ending before '<', or a fold: only its WSP counts (§2.2.3).
        }
        $ctx->fail('Line break in display name', Err::InvalidDisplayNamePhrase);
        if ($ctx->multiple && $ctx->useWhitespaceAsSeparator) {
            $ctx->state = ParserState::END_ADDRESS;
        }
    }

    private function endAddressAtWhitespace(ParseContext $ctx, int $i): void
    {
        $ctx->state = ParserState::END_ADDRESS;
        if ($ctx->multiple) {
            return;
        }
        // Single mode has no next address, so whitespace outside the allowed set
        // (a dangling CR or LF) is invalid trailing content, not a separator.
        for (; $i < $ctx->len && isset(self::WHITESPACE[$ctx->chars[$i]]); ++$i) {
            if (!isset($ctx->allowedWhitespace[$ctx->chars[$i]])) {
                $ctx->fail('Disallowed whitespace after address', Err::WhitespaceInAddress);

                return;
            }
        }
    }

    /**
     * ParserState::ADDRESS '@' handling: reject a misplaced '@', start an obs-route, or
     * flush the accumulated word(s) into the local-part and enter the domain.
     */
    private function handleAddressAt(ParseContext $ctx): void
    {
        if (ParserState::DOMAIN === $ctx->subState) {
            $ctx->fail("Multiple at '@' symbols in email address", Err::MultipleAtSymbols);

            return;
        }
        if (ParserState::AFTER_DOMAIN === $ctx->subState) {
            $ctx->fail("Stray at '@' symbol found after domain name", Err::StrayAtAfterDomain);

            return;
        }

        $hasQuotedWord = $ctx->quoteTemp !== '' || $ctx->addressTempQuoted || $ctx->localPartQuoted;
        if ($this->rejectLocalPartWords($ctx, $hasQuotedWord)) {
            return;
        }
        if ($ctx->options->allowObsRoute && $ctx->obsRoute === '' && $this->isAngleAddrStart($ctx)) {
            // RFC 5322 §4.4 obs-route: '@' with no local part before it.
            $ctx->state = ParserState::OBS_ROUTE;
            $ctx->obsRoute = '@';

            return;
        }
        $this->startDomain($ctx, $hasQuotedWord);
    }

    /** Now that '@' confirms a local part, reject words that cannot form one. */
    private function rejectLocalPartWords(ParseContext $ctx, bool $hasQuotedWord): bool
    {
        if ($ctx->atextAfterQuote) {
            $this->rejectAtextAfterQuote($ctx);
        } elseif (!$hasQuotedWord && $ctx->addressTemp !== '' && in_array($ctx->addressTemp[0], ['/', '|'], true)) {
            $ctx->fail("This character is not allowed at the beginning of an email address (please put in quotes if needed): '{$ctx->addressTemp[0]}'", Err::InvalidCharacterAtStart);
        } elseif (null !== $ctx->specialCharInSubstate) {
            $ctx->fail("Invalid character found in email address local part: '{$ctx->specialCharInSubstate}'", Err::InvalidCharacterInLocalPart);
        } elseif ($ctx->atomBeforeQuote) {
            $ctx->fail('A quoted string in the local part must start it or follow a dot — text cannot immediately precede it', Err::MisplacedQuote);
        } elseif (!$ctx->options->allowObsLocalPart && $this->rejectObsWords($ctx, $hasQuotedWord)) {
            return true;
        } elseif ($ctx->localAtomSplitByComment) {
            // RFC 5322 §3.2.3: a comment cannot split an atom.
            $ctx->fail('A comment cannot appear between characters of an unquoted local part; separate with a dot or quote the local part', Err::AtextAfterComment);
        } else {
            return false;
        }

        return true;
    }

    /**
     * Words only an obs-local-part allows (RFC 5322 §4.4). validateLocalPart() checks
     * the dots of an unquoted local part; with a quoted word they are checked here.
     */
    private function rejectObsWords(ParseContext $ctx, bool $hasQuotedWord): bool
    {
        if ($hasQuotedWord && $ctx->localLeadingDot) {
            $ctx->fail("Email address can not start with '.'", Err::LeadingDot);

            return true;
        }
        if ($hasQuotedWord && $ctx->options->rejectC0Controls && $ctx->localAfterDot) {
            // As in validateLocalPart(), trailing dots stay legal in the legacy
            // configuration for v2.x compatibility.
            $ctx->fail("Email address can not end with '.' before the '@'", Err::LocalPartContainsInvalidChars);

            return true;
        }
        if ($ctx->localMixedWords && $ctx->options->validateQuotedContent) {
            // RFC 5321 §4.1.2 Local-part is Dot-string / Quoted-string, so a
            // Quoted-string is the whole local part.
            $ctx->fail('A quoted word cannot be joined to other words with \'.\'; quote the whole local part', Err::ObsLocalPartNotAllowed);

            return true;
        }

        return false;
    }

    /** Settles the local part from the words read so far. */
    private function startDomain(ParseContext $ctx, bool $hasQuotedWord): void
    {
        $ctx->subState = ParserState::DOMAIN;
        $ctx->localAfterDot = false;
        if ($ctx->addressTemp === '') {
            // Appended: inside <...> earlier words (`a.` in <a."b"@x>) are already there.
            $ctx->flushQuoteToLocalPart();

            return;
        }
        // The last word of `"x"."y"` or `x."y"` (RFC 5322 §3.4.1 word *("." word)).
        $ctx->flushQuoteToWord();
        $ctx->localPartParsed = $ctx->addressTemp;
        $ctx->addressTemp = '';
        $ctx->localPartQuoted = $hasQuotedWord;
        $ctx->addressTempQuoted = false;
        $ctx->addressTempPeriod = 0;
    }

    private function rejectAtextAfterQuote(ParseContext $ctx): void
    {
        $ctx->fail('A quoted string in the local part must be followed by a dot, "@", or the end — text or a second quote cannot immediately follow it', Err::AtextAfterQuotedString);
    }

    /**
     * ParserState::ADDRESS non-atext handling — UTF-8 domain/local-part characters
     * (punycode-tested for the domain) plus rejection of other stray bytes.
     */
    private function handleAddressNonAtext(ParseContext $ctx, string $curChar): void
    {
        switch ($ctx->subState) {
            case ParserState::DOMAIN:
                if ($this->isUtf8Char($curChar) || $this->isDomainChar($ctx, $curChar)) {
                    $ctx->domain .= $curChar;
                } else {
                    $ctx->fail("Invalid character found in domain of email address (please put in quotes if needed): '{$curChar}'", Err::InvalidCharacterInDomain);
                }

                break;
            case ParserState::START:
                $this->handleWordNonAtext($ctx, $curChar);

                break;
            case ParserState::LOCAL_PART:
                $ctx->flushQuoteToLocalPart();
                $ctx->localAfterDot = false;
                if ($this->isUtf8Char($curChar) && $ctx->options->allowUtf8LocalPart) {
                    $ctx->localPartParsed .= $curChar;
                } else {
                    $ctx->fail("Invalid character found in email address local part: '{$curChar}'", Err::InvalidCharacterInLocalPart);
                }

                break;
            default:
                $ctx->fail("Invalid character found in email address (please put in quotes if needed): '{$curChar}'", Err::InvalidCharacterInAddress);
        }
    }

    /** Whether Punycode maps the character to the traditional domain name characters. */
    private function isDomainChar(ParseContext $ctx, string $curChar): bool
    {
        try {
            $punycoded = idn_to_ascii($curChar);

            return $punycoded !== false && preg_match('/[a-z0-9\-]/', $punycoded) === 1;
        } catch (\Exception $e) {
            $this->log('warning', "Email\\Parse->parse - exception trying to convert character '{$curChar}' to punycode\n\$ctx->originalAddress: {$ctx->originalAddress}\n\$emails: {$ctx->emails}");

            return false;
        }
    }

    /** Non-atext in text that is a name or a local part; '<' or '@' decides. */
    private function handleWordNonAtext(ParseContext $ctx, string $curChar): void
    {
        $ctx->flushQuoteToWord();
        $ctx->localAfterDot = false;
        $ctx->nameHasNonAtext = true;

        $isUtf8 = $this->isUtf8Char($curChar);
        if (!$isUtf8 && ($this->isLineBreak($curChar) || ($ctx->options->rejectC0Controls && ($curChar < ' ' || "\x7f" === $curChar)))) {
            $ctx->nameHasControl = true;
        }
        if ('\\' === $curChar) {
            $ctx->tempBackslashes[] = strlen($ctx->addressTemp);
        }
        if (!$isUtf8 || !$ctx->options->allowUtf8LocalPart) {
            // The first one is reported.
            $ctx->specialCharInSubstate ??= $curChar;
        }
        $ctx->addressTemp .= $curChar;
    }

    /**
     * ParserState::SQUARE_BRACKET: accumulate a domain-literal IP until the closing ']'.
     */
    private function handleStateSquareBracket(ParseContext $ctx, string $curChar): void
    {
        $ctx->originalAddress .= $curChar;
        if (']' == $curChar) {
            $ctx->subState = ParserState::AFTER_DOMAIN;
            $ctx->state = ParserState::ADDRESS;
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
     * ParserState::OBS_ROUTE (RFC 5322 §4.4): consume the `@host1,@host2:` source-route
     * prefix inside angle-addr. On `:` resume addr-spec parsing; an unterminated
     * route (`>` or end of input before `:`) is invalid.
     */
    private function handleStateObsRoute(ParseContext $ctx, string $curChar, int $i): int
    {
        if (isset(self::ROUTE_TEXT[$curChar]) && !$ctx->commentEscaped) {
            $text = $this->readRouteText($ctx, $i);
            if ($text !== '') {
                $ctx->originalAddress .= $text;
                $ctx->obsRoute .= $text;

                return $i + strlen($text) - 1;
            }
        }
        $this->handleRouteSpecial($ctx, $curChar, $i);

        return $i;
    }

    /** The rest of a route: separators, comments, literals and its end. */
    private function handleRouteSpecial(ParseContext $ctx, string $curChar, int $i): void
    {
        // ':' and '>' inside a comment or literal are content.
        $inner = $ctx->commentNestLevel > 0 || $ctx->routeInLiteral;
        if (!$inner && $this->endsElement($ctx, $curChar)) {
            $ctx->routeCloses ??= $this->routeCloses($ctx, $i);
            if (!$ctx->routeCloses) {
                // Not an obs-route, so the separator is not part of one.
                $ctx->fail('Incomplete obs-route: missing colon', Err::IncompleteAddress);
                $ctx->state = ParserState::END_ADDRESS;

                return;
            }
        }
        $ctx->originalAddress .= $curChar;
        $this->trackRouteNesting($ctx, $curChar);

        if ($inner) {
            $ctx->obsRoute .= $curChar;

            return;
        }
        switch ($curChar) {
            case '"':
                // RFC 5322 §4.4 obs-domain-list has no quoted-string.
                $ctx->fail("Invalid source route: '{$ctx->obsRoute}\"'", Err::DomainInvalid);

                break;
            case ':':
                $ctx->state = ParserState::ADDRESS;
                $ctx->subState = ParserState::LOCAL_PART;
                if (!$this->isValidRoute($ctx)) {
                    $ctx->fail("Invalid source route: '{$ctx->obsRoute}'", Err::DomainInvalid);
                }

                break;
            case '>':
                // `<@host>` without a colon.
                $ctx->fail('Incomplete obs-route: missing colon before closing angle-bracket', Err::IncompleteAddress);
                $ctx->inAngleAddr = false;
                $ctx->state = ParserState::ADDRESS;
                $ctx->subState = ParserState::AFTER_DOMAIN;

                break;
            default:
                $ctx->obsRoute .= $curChar;
        }
    }

    /** The ROUTE_TEXT at $i, up to a separator. */
    private function readRouteText(ParseContext $ctx, int $i): string
    {
        $text = '';
        while (isset(self::ROUTE_TEXT[$c = $ctx->chars[$i] ?? '']) && !$this->endsElement($ctx, $c)) {
            $text .= $c;
            ++$i;
        }

        return $text;
    }

    /** Follows comments, with their quoted-pairs, and domain literals through a source route. */
    private function trackRouteNesting(ParseContext $ctx, string $curChar): void
    {
        if ($ctx->commentEscaped) {
            $ctx->commentEscaped = false;
        } elseif ($ctx->routeInLiteral) {
            $ctx->routeInLiteral = ']' !== $curChar;
        } elseif ('(' === $curChar) {
            ++$ctx->commentNestLevel;
        } elseif ($ctx->commentNestLevel === 0) {
            $ctx->routeInLiteral = '[' === $curChar;
        } elseif (')' === $curChar) {
            --$ctx->commentNestLevel;
        } elseif ('\\' === $curChar) {
            $ctx->commentEscaped = true;
        }
    }

    /** RFC 5322 §4.4 obs-domain-list, with the UTF-8 and folding rules of the options. */
    private function isValidRoute(ParseContext $ctx): bool
    {
        if (!preg_match(self::OBS_DOMAIN_LIST, $ctx->obsRoute)
            || (!$ctx->allowFolding && strpbrk($ctx->obsRoute, "\r\n") !== false)) {
            return false;
        }
        if ($ctx->options->allowUtf8Domain) {
            return true;
        }
        $withoutComments = (string) preg_replace('/(\[[^\]]*+\])|(\((?:[^()\\\\]|\\\\.|(?2))*+\))/s', '$1', $ctx->obsRoute);

        return !preg_match(self::NON_ASCII, $withoutComments);
    }

    /**
     * ParserState::QUOTE: accumulate a quoted-string, honouring backslash escapes and
     * rejecting bare C0 controls, until the real closing quote returns to
     * ParserState::ADDRESS.
     *
     * @return int Index of the last character consumed
     */
    private function handleStateQuote(ParseContext $ctx, string $curChar, int $i): int
    {
        $ctx->originalAddress .= $curChar;
        $escaped = $ctx->quoteEscaped;
        $ctx->quoteEscaped = '\\' === $curChar && !$escaped;
        if ('"' === $curChar && !$escaped) {
            // The real closing quote; `\"` is a quoted-pair (RFC 5322 §3.2.1). Record
            // that a quote was seen: an empty quoted-string leaves quote_temp empty.
            $ctx->state = ParserState::ADDRESS;
            $ctx->localPartQuoted = true;
            $ctx->afterClosingQuote = true;

            return $this->reopenQuotes($ctx, $i);
        }
        if (!$escaped && ("\r" === $curChar || "\n" === $curChar) && $this->isFold($ctx, $i)) {
            return $i; // Folding is not content (RFC 5322 §2.2.3, §3.2.4).
        }
        if (isset(self::C0_CONTROLS[$curChar]) && $ctx->options->rejectC0Controls) {
            // qtext (RFC 5322 §3.2.4) excludes C0 controls; a bare CR or LF
            // inside a quoted-string is not valid (only a CRLF fold with WSP is).
            $ctx->fail('Control character in quoted string', Err::InvalidCharInQuotedString);

            return $i;
        }
        $ctx->quoteTemp .= $curChar;

        return $i;
    }

    /**
     * Quoted words back to back (`"a""b"`) before '<': reopen at once, so a long run
     * of quotes costs one step. '@' settles whether it is an error.
     *
     * @return int Index of the last quote consumed
     */
    private function reopenQuotes(ParseContext $ctx, int $i): int
    {
        while (ParserState::START === $ctx->subState && '"' === ($ctx->chars[$i + 1] ?? '') && !isset($ctx->separators['"'])) {
            $ctx->originalAddress .= '"';
            $ctx->atextAfterQuote = true;
            ++$i;
            if ('"' !== ($ctx->chars[$i + 1] ?? '')) {
                $ctx->state = ParserState::QUOTE;
                $ctx->afterClosingQuote = false;

                break;
            }
            $ctx->originalAddress .= '"';
            ++$i;
        }

        return $i;
    }

    /**
     * ParserState::COMMENT (RFC 5322 §3.2.2): accumulate comment text, tracking nesting
     * and quoted-pairs.
     *
     * @return int Index of the last character consumed
     */
    private function handleStateComment(ParseContext $ctx, string $curChar, int $i): int
    {
        if (isset(self::ATEXT[$curChar])) {
            // Plain text, read to the end of the word at once.
            for ($text = $curChar; isset(self::ATEXT[$next = $ctx->chars[$i + 1] ?? '']); ++$i) {
                $text .= $next;
            }
            $ctx->originalAddress .= $text;
            $ctx->commentTemp .= $text;
            $ctx->commentEscaped = false;

            return $i;
        }

        $ctx->originalAddress .= $curChar;
        if ($this->isControlInComment($ctx, $curChar, $i)) {
            // Checked before the quoted-pair target: a backslash does not make a control legal.
            $ctx->fail('Control character in comment', Err::ControlCharInComment);
        } elseif ($ctx->commentEscaped) {
            // Target of a quoted-pair (RFC 5322 §3.2.1): literal, never structural.
            $ctx->commentEscaped = false;
            $ctx->commentTemp .= $curChar;
        } elseif ('\\' === $curChar) {
            $ctx->commentEscaped = true;
        } elseif (')' === $curChar && 1 === $ctx->commentNestLevel) {
            $this->closeComment($ctx);
        } elseif (("\r" !== $curChar && "\n" !== $curChar) || !$this->isFold($ctx, $i)) {
            // Folding is not content (RFC 5322 §2.2.3, §3.2.2).
            $ctx->commentNestLevel += self::COMMENT_NESTING[$curChar] ?? 0;
            $ctx->commentTemp .= $curChar;
        }

        return $i;
    }

    /**
     * ctext (RFC 5322 §3.2.2) excludes C0 controls, and RFC 6532 §3.1 excludes C1
     * controls. A CR or LF is allowed only in a fold.
     */
    private function isControlInComment(ParseContext $ctx, string $curChar, int $i): bool
    {
        if (isset(self::C0_CONTROLS[$curChar])) {
            return $ctx->options->rejectC0Controls
                && ($ctx->commentEscaped || ("\r" !== $curChar && "\n" !== $curChar) || !$this->isFold($ctx, $i));
        }

        return $ctx->options->rejectC1Controls && preg_match(self::C1_CONTROL, $curChar) === 1;
    }

    /** The end of a comment: keeps its text, and notes the word it may have split. */
    private function closeComment(ParseContext $ctx): void
    {
        $ctx->commentNestLevel = 0;
        if ($ctx->commentTemp !== '') {
            $ctx->comments[] = $ctx->commentTemp;
            $ctx->commentTemp = '';
        }
        $ctx->state = ParserState::ADDRESS;
        // A token resuming the word is rejected later. A quoted-string counts as a
        // word: "x"(c)y is as invalid as x(c)y. Names and closed domains are excluded.
        if (ParserState::LOCAL_PART === $ctx->subState || ParserState::START === $ctx->subState) {
            if ('' !== $ctx->addressTemp || '' !== $ctx->localPartParsed || $ctx->localPartQuoted) {
                // `a.(c)b` splits no atom (§4.4: CFWS around each word).
                $ctx->commentAfterLocalAtext = !$ctx->localAfterDot;
            }
        } elseif (ParserState::DOMAIN === $ctx->subState && '' !== $ctx->domain && !str_ends_with($ctx->domain, '.')) {
            $ctx->commentAfterDomainAtext = true;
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
        $word = $ctx->addressTemp . $ctx->quoteTemp;
        $quoted = $ctx->localPartQuoted || $ctx->addressTempQuoted;
        if ($word === '' && !$quoted) {
            return;
        }
        $ctx->nameHasWord = true;
        $ctx->nameHasQuoted = $ctx->nameHasQuoted || $quoted;
        $ctx->nameQuoted = $quoted;

        if ($ctx->addressTempPeriod > 0) {
            $ctx->fail('Periods within the display name of an email address must appear in quotes, such as "John Q. Public" <john@qpublic.com> according to RFC 5322', Err::UnquotedPeriodInDisplayName);
        }

        if ($ctx->tempGaps === [] && $ctx->tempBackslashes === []) {
            $ctx->nameParsed .= $word;
        } else {
            $this->appendNameWord($ctx, $word);
        }

        $ctx->addressTemp = '';
        $ctx->quoteTemp = '';
        $ctx->addressTempQuoted = false;
        $ctx->localPartQuoted = false;
        $ctx->atextAfterQuote = false;
        $ctx->atomBeforeQuote = false;
        $ctx->localLeadingDot = false;
        $ctx->localMixedWords = false;
        $ctx->localAfterDot = false;
    }

    /** Appends a word that holds comments or unquoted backslashes to the name. */
    private function appendNameWord(ParseContext $ctx, string $word): void
    {
        // Piecewise: a space where a comment stood between words, and the
        // position of each unquoted backslash (see displayName()).
        $from = 0;
        foreach ([...array_keys($ctx->tempGaps), strlen($word)] as $to) {
            foreach ($ctx->tempBackslashes as $at) {
                if ($at >= $from && $at < $to) {
                    $ctx->nameBackslashes[] = strlen($ctx->nameParsed) + $at - $from;
                }
            }
            $ctx->nameParsed .= substr($word, $from, $to - $from);
            if ($to < strlen($word) && $to > $from) {
                $ctx->nameParsed .= ' ';
            }
            $from = $to;
        }
        $ctx->tempGaps = [];
        $ctx->tempBackslashes = [];
    }

    /**
     * Settles nameParsed / nameQuoted. One quoted word makes the whole name a
     * quoted-string, unless the text is a plain atext phrase (RFC 5322 §3.2.5)
     * ending in an unquoted word, which keeps its unquoted form.
     */
    private function finishDisplayName(ParseContext $ctx): void
    {
        if ($ctx->nameParsed === '') {
            return;
        }
        $name = rtrim($ctx->nameParsed);
        if ($ctx->nameHasQuoted && !$ctx->nameQuoted) {
            $ctx->nameQuoted = !preg_match('#^(?![/| \t])[A-Za-z0-9!\#$%&\'*+\-/=?^_`{|}~ \t]*$#D', $name);
            foreach (array_keys($ctx->bannedChars) as $char) {
                $ctx->nameQuoted = $ctx->nameQuoted || str_contains($name, (string) $char);
            }
        }
        if ($ctx->nameQuoted) {
            // An unquoted backslash is literal; inside quotes it must be escaped.
            foreach (array_reverse($ctx->nameBackslashes) as $at) {
                $name = substr_replace($name, '\\', $at, 0);
            }
            // Trailing whitespace goes together with the backslash quoting it (`"a\ "`).
            while ((strlen($name) - strlen(rtrim($name, '\\'))) % 2 === 1) {
                $name = rtrim(substr($name, 0, -1));
            }
        }
        $ctx->nameParsed = $name;
    }

    /**
     * Validates the accumulated email address parts and appends the result to $emailAddresses.
     *
     * The first error found is the one reported, so the order of the checks matters.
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
            $this->validateDomain($ctx, $i);
        }
        $this->finishDisplayName($ctx);
        $ctx->originalAddress = rtrim($ctx->originalAddress);
        if (!$ctx->invalid) {
            $this->validateStructure($ctx);
        }
        // After the structural checks, so the normalizer never sees a rejected address.
        if (!$ctx->invalid) {
            $this->applyLocalPartRules($ctx);
        }
        if (!$ctx->invalid && $ctx->options->requireFqdn && !$this->isFqdn($ctx->domain)) {
            $ctx->fail('Domain must be a fully-qualified domain name', Err::FqdnRequired);
        }
        if (!$ctx->invalid && $ctx->options->enforceLengthLimits) {
            $this->validateLengths($ctx);
        }

        $emailAddresses[] = $this->buildAddress($ctx);

        return $ctx->invalid;
    }

    /** The domain or address literal: RFC 5321 §4.1.2, §4.1.3. */
    private function validateDomain(ParseContext $ctx, int $i): void
    {
        // DNS root-label dot ("example.com.", RFC 1034 §3.1 presentation form).
        // Neither RFC 5321 §4.1.2 Domain nor RFC 5322 dot-atom allows it: rejected
        // under rejectTrailingDot (the RFC presets), else stripped for leniency.
        $trailingDot = str_ends_with($ctx->domain, '.');
        if ($trailingDot && !$ctx->options->rejectTrailingDot) {
            $ctx->domain = substr($ctx->domain, 0, -1);
        }
        // Checked on the mapped form: IDNA turns full-width digits and dots into ASCII.
        $mapped = $ctx->domain;
        $domainAscii = $ctx->options->allowUtf8Domain ? $this->normalizeDomainAscii($mapped) : $mapped;
        $quad = (string) $domainAscii;
        if (preg_match('/^\d+\.\d+\.\d+\.\d+$/D', $quad)) {
            $ctx->ip = $quad;
            $ctx->domain = '';
        }

        if ($ctx->addressTemp !== '' || $ctx->quoteTemp !== '') {
            $ctx->fail('Incomplete address', Err::IncompleteAddress);
            $this->log('error', "Email\\Parse->addAddress - corruption during parsing - leftovers:\n\$i: {$i}\n\$ctx->addressTemp : {$ctx->addressTemp}\n\$ctx->quoteTemp: {$ctx->quoteTemp}\n");
            // @codeCoverageIgnoreStart
        } elseif ($ctx->ip !== '' && $ctx->domain !== '') {
            // Unreachable: an address cannot end with both an IP literal and a
            // domain set. A 500k-input fuzz confirmed this branch is dead;
            // kept as defensive depth.
            $ctx->fail('Confusion during parsing', Err::ParserConfusion);
            $this->log('error', "Email\\Parse->addAddress - both an IP address '{$ctx->ip}' and a domain '{$ctx->domain}' found for the email address '{$ctx->originalAddress}'\n");
            // @codeCoverageIgnoreEnd
        } elseif ($ctx->ip !== '') {
            $this->validateAddressLiteral($ctx);
        } elseif ($trailingDot && $ctx->options->rejectTrailingDot) {
            $ctx->fail('Domain must not end with a trailing dot', Err::TrailingDotNotAllowed);
        } elseif ($ctx->domain !== '') {
            $this->validateHostName($ctx, $mapped, $domainAscii);
        }
    }

    /** RFC 5321 §4.1.3. A bare dotted quad is stored as a literal too. */
    private function validateAddressLiteral(ParseContext $ctx): void
    {
        if (!$ctx->options->allowDomainLiteral) {
            $ctx->fail('Domain literal not allowed: [' . $ctx->ip . ']', Err::DomainLiteralNotAllowed);

            return;
        }
        $invalid = "IP address invalid: '{$ctx->ip}' does not appear to be a valid";
        $checkRange = $ctx->options->validateIpGlobalRange;
        if (filter_var($ctx->ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            if ($checkRange && !$this->validateIpGlobalRange($ctx->ip, FILTER_FLAG_IPV4)) {
                $ctx->fail($invalid . ' IP address in the global range', Err::IpNotInGlobalRange);
            }

            return;
        }
        // ABNF strings are case-insensitive (RFC 5234 §2.3).
        $ipv6 = 0 === stripos($ctx->ip, 'IPv6:') ? substr($ctx->ip, 5) : '';
        if (filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            $ctx->fail($invalid . ' IP address', Err::InvalidIpAddress);
        } elseif ($checkRange && !$this->validateIpGlobalRange($ipv6, FILTER_FLAG_IPV6)) {
            $ctx->fail($invalid . ' IPv6 address in the global range', Err::Ipv6NotInGlobalRange);
        }
    }

    /** @param string|null $domainAscii the A-label form of $mapped, null when it has none */
    private function validateHostName(ParseContext $ctx, string $mapped, ?string $domainAscii): void
    {
        // RFC 5321 §4.1.2 Domain is ASCII; U-labels need RFC 6531 (allowUtf8Domain).
        if (!$ctx->options->allowUtf8Domain && preg_match(self::NON_ASCII, $ctx->domain)) {
            $ctx->fail("UTF-8 characters not allowed in domain: {$ctx->domain}", Err::Utf8NotAllowedInDomain);

            return;
        }
        // RFC 6531 §3.3 / RFC 5891 §5.2: U-labels must be in NFC before IDNA processing.
        if ($ctx->options->applyNfcNormalization) {
            $nfc = $this->normalizeUtf8($ctx->domain);
            $ctx->domain = $nfc !== false ? $nfc : $ctx->domain;
        }
        if ($ctx->domain !== $mapped) {
            $domainAscii = $this->normalizeDomainAscii($ctx->domain);
        }
        if ($domainAscii === null) {
            $ctx->fail("Can't convert domain {$ctx->domain} to punycode", Err::PunycodeConversionFailed);

            return;
        }
        if ($domainAscii !== $ctx->domain) {
            $ctx->domainAscii = $domainAscii;
        }
        $result = $this->validateDomainName($domainAscii);
        if (!$result['valid']) {
            $ctx->fail(isset($result['reason']) ? 'Domain invalid: '.$result['reason'] : 'Domain invalid for some unknown reason', $result['code'] ?? Err::DomainInvalid);
        }
    }

    /** The name and the angle brackets (RFC 5322 §3.4 mailbox = name-addr / addr-spec). */
    private function validateStructure(ParseContext $ctx): void
    {
        if ($ctx->domain === '' && $ctx->ip === '') {
            $ctx->fail('Email address needs a domain after the \'@\'', Err::MissingDomain);
        } elseif ($ctx->options->validateDisplayNamePhrase && $ctx->hadAngleAddr && $ctx->nameHasNonAtext) {
            // RFC 5322 §3.2.5 phrase = 1*word, a word being an atom or a quoted-string.
            $ctx->fail("Display name '{$ctx->nameParsed}' must be a quoted-string or atext-only phrase per RFC 5322 §3.2.5", Err::InvalidDisplayNamePhrase);
        } elseif ($ctx->inAngleAddr) {
            $ctx->fail("No closing angle bracket: '>'", Err::IncompleteAddress);
        } elseif (!$ctx->options->allowNameWithoutAngleAddr && !$ctx->hadAngleAddr && $ctx->nameHasWord) {
            $ctx->fail("Display name '{$ctx->nameParsed}' must be followed by an address in angle brackets", Err::NameWithoutAngleAddr);
        }
    }

    /** Validates the local part, then applies NFC and the caller's localPartNormalizer. */
    private function applyLocalPartRules(ParseContext $ctx): void
    {
        $result = $this->validateLocalPart($ctx);
        if (!$result['valid']) {
            $ctx->fail($result['reason'], $result['code'] ?? null);

            return;
        }
        if ($result['normalized'] !== null) {
            $ctx->localPartParsed = $result['normalized'];
        }

        $normalizer = $ctx->options->localPartNormalizer;
        if ($normalizer !== null) {
            $ctx->localPartParsed = $normalizer($ctx->localPartParsed, $ctx->domain);
        }
    }

    /** Whether the domain has a dot between two labels. An address literal has no domain and passes. */
    private function isFqdn(string $domain): bool
    {
        $dot = strpos($domain, '.');

        return $domain === '' || ($dot !== false && $dot !== 0 && $dot !== strlen($domain) - 1);
    }

    /** RFC 5321 §4.5.3.1 limits, in octets of the wire form: quotes and brackets included. */
    private function validateLengths(ParseContext $ctx): void
    {
        $limits = $ctx->options->lengthLimits;
        $localPartLength = strlen($ctx->localPartParsed) + ($ctx->localPartQuoted ? 2 : 0);
        $domainLength = $ctx->ip !== '' ? strlen($ctx->ip) + 2 : strlen($ctx->domain);

        if ($localPartLength > $limits->maxLocalPartLength) {
            $ctx->fail("Email address before the '@' can not be greater than {$limits->maxLocalPartLength} octets per RFC 5321", Err::LocalPartTooLong);
        } elseif ($localPartLength + 1 + $domainLength > $limits->maxTotalLength) {
            $ctx->fail("Email addresses can not be greater than {$limits->maxTotalLength} octets per RFC 3696 EID 1690", Err::TotalLengthExceeded);
        }
    }

    /**
     * The result array. `address` and `simple_address` are rebuilt from the parts,
     * without comments and with the quotes they need.
     *
     * @return array<string, mixed>
     */
    private function buildAddress(ParseContext $ctx): array
    {
        $name = $ctx->nameQuoted ? "\"{$ctx->nameParsed}\"" : $ctx->nameParsed;
        $localPart = $ctx->localPartQuoted ? "\"{$ctx->localPartParsed}\"" : $ctx->localPartParsed;
        $domainPart = $ctx->ip !== '' ? '['.$ctx->ip.']' : $ctx->domain;
        $simpleAddress = $ctx->invalid ? '' : "{$localPart}@{$domainPart}";

        return [
            'address' => $ctx->invalid || $name === '' ? $simpleAddress : "{$name} <{$simpleAddress}>",
            'simple_address' => $simpleAddress,
            'original_address' => $ctx->originalAddress,
            'name' => $name,
            'name_parsed' => $ctx->nameParsed,
            'local_part' => $localPart,
            'local_part_parsed' => $ctx->localPartParsed,
            'domain_part' => $domainPart,
            'domain' => $ctx->domain,
            'domain_ascii' => $ctx->options->includeDomainAscii ? $ctx->domainAscii : null,
            'ip' => $ctx->ip,
            'invalid' => $ctx->invalid,
            'invalid_reason' => $ctx->invalidReason,
            'invalid_reason_code' => $ctx->invalidReasonCode,
            'comments' => $ctx->comments,
            'obs_route' => $ctx->obsRoute !== '' ? $ctx->obsRoute : null,
            'domain_is_suspicious' => $this->isDomainConfusable($ctx->domain),
        ];
    }

    /**
     * Returns true if the character is a non-ASCII byte (multi-byte UTF-8 code point).
     * The first byte of any multi-byte UTF-8 sequence is always >= 0x80.
     */
    protected function isUtf8Char(string $char): bool
    {
        return ord($char[0]) > 127;
    }

    /**
     * Whether a domain looks like a mixed-script / confusable (homograph) spoof —
     * e.g. `аpple.com` with a Cyrillic `а`. Uses the intl Spoofchecker's default
     * checks (which flag mixed-script and confusable strings) on the Unicode
     * (U-label) domain. Off unless ParseOptions::$detectConfusableDomain is set;
     * a legitimate single-script international domain (e.g. `почта.рф`) is not
     * flagged. This is a security-policy signal, not an RFC validity check.
     */
    private function isDomainConfusable(string $domain): bool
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
     * @return array{valid: bool, reason: ?string, code: ?ParseErrorCode, normalized: ?string}
     */
    private function validateLocalPart(ParseContext $ctx): array
    {
        $opts = $ctx->options;
        $localPart = $ctx->localPartParsed;
        $quoted = $ctx->localPartQuoted;

        // RFC 6531 §3.3 / RFC 6532 §3.2: gate UTF-8 presence before other checks
        // (allowUtf8LocalPart is false in rfc5321() and rfc5322() presets)
        $hasUtf8 = (bool) preg_match('/[^\x00-\x7F]/', $localPart);
        if ($hasUtf8 && !$opts->allowUtf8LocalPart) {
            return $this->localPartError('UTF-8 characters not allowed in local part', Err::Utf8NotAllowedInLocalPart);
        }

        return $quoted
            ? $this->validateQuotedLocalPart($opts, $localPart, $hasUtf8)
            : $this->validateUnquotedLocalPart($opts, $localPart, $hasUtf8);
    }

    /** @return array{valid: bool, reason: ?string, code: ?ParseErrorCode, normalized: ?string} */
    private function localPartError(string $reason, ParseErrorCode $code): array
    {
        return ['valid' => false, 'reason' => $reason, 'code' => $code, 'normalized' => null];
    }

    /** @return array{valid: bool, reason: ?string, code: ?ParseErrorCode, normalized: ?string} */
    private function validateQuotedLocalPart(ParseOptions $opts, string $localPart, bool $hasUtf8): array
    {
        if (!$opts->allowQuotedString) {
            return $this->localPartError('Quoted local part not allowed', Err::QuotedStringNotAllowed);
        }
        if ($opts->rejectEmptyQuotedLocalPart && $localPart === '') {
            return $this->localPartError('Empty quoted local part not allowed', Err::EmptyQuotedLocalPart);
        }
        $error = $opts->validateQuotedContent ? $this->quotedContentError($opts, $localPart) : null;
        if ($error !== null) {
            return $error;
        }

        // RFC 6532 §3.1 NFC. A letter that composed with a mark after it is no
        // longer a legal quoted-pair target (§3.2.1 VCHAR), so drop that backslash.
        $normalized = null;
        if ($opts->applyNfcNormalization && $hasUtf8) {
            $nfc = $this->normalizeUtf8($localPart);
            if ($nfc === false) {
                return $this->localPartError('Local part cannot be NFC normalized', Err::LocalPartCannotBeNormalized);
            }
            $nfc = (string) preg_replace_callback(
                '/\\\\(.)/su',
                static fn (array $m): string => strlen($m[1]) > 1 ? $m[1] : $m[0],
                $nfc
            );
            $normalized = $nfc !== $localPart ? $nfc : null;
        }

        return ['valid' => true, 'reason' => null, 'code' => null, 'normalized' => $normalized];
    }

    /**
     * RFC 5321 §4.1.2 QcontentSMTP, plus UTF-8 when allowed (RFC 6531 §3.3).
     *
     * @return array{valid: bool, reason: ?string, code: ?ParseErrorCode, normalized: ?string}|null
     */
    private function quotedContentError(ParseOptions $opts, string $localPart): ?array
    {
        $len = strlen($localPart);
        for ($i = 0; $i < $len; $i++) {
            $byte = ord($localPart[$i]);
            if ($localPart[$i] === '\\') {
                // quoted-pairSMTP: a backslash and %d32-126, checked as one.
                ++$i;
                if ($i >= $len) {
                    return $this->localPartError('Trailing backslash in quoted string', Err::TrailingBackslashInQuotedString);
                }
                $byte = ord($localPart[$i]);
                if ($byte < 32 || $byte > 126) {
                    return $this->localPartError('Invalid escaped character in quoted string', Err::InvalidEscapedCharInQuotedString);
                }
            } elseif (!$this->isQtext($byte) && !($opts->allowUtf8LocalPart && $byte > 127)) {
                return $this->localPartError('Invalid character in quoted string: byte ' . $byte, Err::InvalidCharInQuotedString);
            }
        }

        if ($opts->rejectC1Controls && preg_match(self::C1_CONTROL, $localPart)) {
            return $this->localPartError('C1 control character in quoted string', Err::C1ControlInQuotedString);
        }

        return null;
    }

    /** qtextSMTP: %d32-33 / %d35-91 / %d93-126 (RFC 5321 §4.1.2). */
    private function isQtext(int $byte): bool
    {
        return $byte >= 32 && $byte <= 126 && $byte !== 34 && $byte !== 92;
    }

    /** @return array{valid: bool, reason: ?string, code: ?ParseErrorCode, normalized: ?string} */
    private function validateUnquotedLocalPart(ParseOptions $opts, string $localPart, bool $hasUtf8): array
    {
        // RFC 5321 §4.1.2: atext excludes C0 controls. RFC 6530 §10.1 also prohibits
        // C1 controls (U+0080-U+009F).
        if ($opts->rejectC0Controls && preg_match('/[\x00-\x1F]/', $localPart)) {
            return $this->localPartError('C0 control character in local part', Err::C0ControlInLocalPart);
        }
        if ($opts->rejectC1Controls && $hasUtf8 && preg_match(self::C1_CONTROL, $localPart)) {
            return $this->localPartError('C1 control character in local part', Err::C1ControlInLocalPart);
        }

        $nfc = $opts->applyNfcNormalization ? $this->normalizeUtf8($localPart) : $localPart;
        if ($nfc === false) {
            return $this->localPartError('Local part cannot be NFC normalized', Err::LocalPartCannotBeNormalized);
        }
        if ($hasUtf8 && !mb_check_encoding($nfc, 'UTF-8')) {
            return $this->localPartError('Invalid UTF-8 encoding in local part', Err::InvalidUtf8Encoding);
        }
        // RFC 6531 §3.3 extends atext with UTF8-non-ascii; spaces, controls and
        // invisible formatting characters are refused unquoted all the same.
        if (($hasUtf8 && preg_match(ParseContext::UTF8_NOT_ATEXT, $nfc)) || !preg_match($this->localPartPattern($opts), $nfc)) {
            return $this->localPartError('Local part contains invalid characters', Err::LocalPartContainsInvalidChars);
        }

        return ['valid' => true, 'reason' => null, 'code' => null, 'normalized' => $nfc !== $localPart ? $nfc : null];
    }

    /**
     * The unquoted local part: RFC 5322 §3.2.3 dot-atom-text, or §4.4 obs-local-part.
     *
     * @return non-empty-string
     */
    private function localPartPattern(ParseOptions $opts): string
    {
        $atext = 'A-Za-z0-9!#$%&\'*+\-\/=?^_`{|}~' . ($opts->allowUtf8LocalPart ? '\x{80}-\x{10FFFF}' : '');
        $flags = $opts->allowUtf8LocalPart ? 'uD' : 'D';
        if ($opts->allowObsLocalPart) {
            return "/^[{$atext}.]+$/{$flags}"; // dots anywhere
        }
        // Without rejectC0Controls (legacy) a trailing dot stays legal, as in v2.x.
        $trailingDot = $opts->rejectC0Controls ? '' : '\.?';

        return "/^[{$atext}]+(?:\\.[{$atext}]+)*{$trailingDot}$/{$flags}";
    }

    /**
     * Normalize a UTF-8 string using NFC normalization form.
     * RFC 6532 §3.1 recommends NFC normalization for internationalized email addresses.
     *
     * @param string $str The string to normalize
     * @return string|false The normalized string, or false on failure
     */
    protected function normalizeUtf8(string $str): string|false
    {
        if (!preg_match(self::NON_ASCII, $str)) {
            return $str; // ASCII is already in NFC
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
     */
    protected function normalizeDomainAscii(string $domain): ?string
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
    private function validateDomainName(string $domain): array
    {
        // RFC 5321 §4.5.3.1.2: total domain length limit is in octets
        if (strlen($domain) > 255) {
            return ['valid' => false, 'reason' => 'Domain name too long', 'code' => Err::DomainTooLong];
        } else {
            // $domain is always ASCII here (post-punycode, via normalizeDomainAscii),
            // so a plain explode on the label separator is sufficient. This avoids
            // mb_regex_encoding(), deprecated since PHP 8.6 (the underlying oniguruma
            // library is no longer maintained). See GitHub issue #57.
            // Labels are guaranteed non-empty: the state machine rejects consecutive
            // and edge dots (ConsecutiveDots) before the domain validator runs.
            $parts = explode('.', $domain);
            $maxLabelLen = $this->options->lengthLimits->maxDomainLabelLength;
            foreach ($parts as $part) {
                if (strlen($part) > $maxLabelLen) {
                    return ['valid' => false, 'reason' => "Domain name part '{$part}' must be less than {$maxLabelLen} octets", 'code' => Err::DomainLabelTooLong];
                }
                if (!preg_match('/^[a-zA-Z0-9\-]+$/D', $part)) {
                    return ['valid' => false, 'reason' => "Domain name '{$domain}' can only contain letters a through z, numbers 0 through 9 and hyphen.  The part '{$part}' contains characters outside of that range.", 'code' => Err::DomainContainsInvalidChars];
                }
                if ('-' == substr($part, 0, 1) || '-' == substr($part, -1)) {
                    return ['valid' => false, 'reason' => "Parts of the domain name '{$domain}' can not start or end with '-'.  This part does: {$part}", 'code' => Err::DomainLabelStartsOrEndsWithHyphen];
                }
            }
        }

        return ['valid' => true];
    }
}
