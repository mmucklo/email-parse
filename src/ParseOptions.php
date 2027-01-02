<?php

namespace Email;

class ParseOptions
{
    /**
     * @var bool
     * @readonly
     */
    public $allowUtf8LocalPart;

    /**
     * @var bool
     * @readonly
     */
    public $allowObsLocalPart;

    /**
     * @var bool
     * @readonly
     */
    public $allowQuotedString;

    /**
     * @var bool
     * @readonly
     */
    public $validateQuotedContent;

    /**
     * @var bool
     * @readonly
     */
    public $rejectEmptyQuotedLocalPart;

    /**
     * @var bool
     * @readonly
     */
    public $allowUtf8Domain;

    /**
     * @var bool
     * @readonly
     */
    public $allowDomainLiteral;

    /**
     * @var bool
     * @readonly
     */
    public $requireFqdn;

    /**
     * @var bool
     * @readonly
     */
    public $validateIpGlobalRange;

    /**
     * @var bool
     * @readonly
     */
    public $rejectC0Controls;

    /**
     * @var bool
     * @readonly
     */
    public $rejectC1Controls;

    /**
     * @var bool
     * @readonly
     */
    public $applyNfcNormalization;

    /**
     * @var bool
     * @readonly
     */
    public $enforceLengthLimits;

    /**
     * @var bool
     * @readonly
     */
    public $includeDomainAscii;

    /**
     * @var bool
     * @readonly
     */
    public $validateDisplayNamePhrase;

    /**
     * @var bool
     * @readonly
     */
    public $allowNameWithoutAngleAddr;

    /**
     * @var bool
     * @readonly
     */
    public $separatorEndsDomainLiteral;

    /**
     * @var bool
     * @readonly
     */
    public $strictIdna;

    /**
     * @var bool
     * @readonly
     */
    public $allowObsRoute;

    /**
     * @readonly
     * @var bool
     */
    public $trimSingleAddressWhitespace;

    /**
     * @readonly
     * @var bool
     */
    public $strictMultiWhitespace;

    /**
     * @readonly
     * @var bool
     */
    public $rejectTrailingDot;

    /**
     * @var bool
     */
    public $detectConfusableDomain;

    /**
     * @var ?\Closure
     * @readonly
     */
    public $localPartNormalizer;
    /** @var array<string, bool> */
    private $bannedChars = [];
    /** @var array<string, bool> */
    private $separators = [];
    /**
     * @var bool
     */
    private $useWhitespaceAsSeparator;
    /**
     * @var \Email\LengthLimits
     */
    private $lengthLimits;
    /**
     * Whitespace characters treated as insignificant (folding/separators in
     * multi-address mode; trimmable). A whitespace character outside this set is
     * an invalid character. In single-address parsing, CR and LF count only as part
     * of a fold (CRLF before a space or tab, RFC 5322 §2.2.3), unless
     * trimSingleAddressWhitespace is on.
     *
     * @var array<string, bool>
     */
    private $allowedWhitespace = [];
    /**
     * Whether parseSingle() ignores text after the address.
     *
     * @var bool
     * @readonly
     */
    public $allowTextAfterAddress;

    /**
     * What an accidental line break becomes: ' ', '', or null to refuse it.
     *
     * @var string|null
     * @readonly
     */
    public $lineBreakReplacement;
    /** @var array<string, true> Rules that only raise a notice until 4.0, see isDeferred(). */
    private $deferred = [];

    /**
     * The defaults are the behavior of v2.x. Presets such as rfc5322() follow an RFC,
     * and `withX()` returns a copy with one option changed.
     *
     * @param array<string>     $bannedChars
     * @param array<string>     $separators
     * @param array<string>     $allowedWhitespace
     * @param LengthLimits|null $lengthLimits       Email length limits; RFC defaults when null.
     *
     * @param bool              $allowUtf8LocalPart        Allow UTF-8 in local-part (RFC 6531 §3.3, 6532 §3.2).
     * @param bool|null         $allowObsLocalPart         Allow obs-local-part (RFC 5322 §4.4: `"a".b`), and leading, trailing and consecutive dots, which no RFC allows. Off when null.
     * @param bool              $allowQuotedString         Allow quoted-string local-part (RFC 5322 §3.2.4, 5321 §4.1.2).
     * @param bool              $validateQuotedContent     Validate quoted strings by RFC 5321 §4.1.2: qtext/quoted-pair rules, and a quoted string must be the whole local part (`"a".b` is rejected unless allowObsLocalPart).
     * @param bool              $rejectEmptyQuotedLocalPart Reject `""@domain` (RFC 5321 EID 5414).
     * @param bool              $allowUtf8Domain           Allow U-label domains (RFC 6531 §3.3, 5890/5891).
     * @param bool              $allowDomainLiteral        Allow `[IP]` / `[IPv6:addr]` (RFC 5321 §4.1.3).
     * @param bool              $requireFqdn               Require fully-qualified domain name (RFC 5321 §2.3.5).
     * @param bool              $validateIpGlobalRange     Validate IP literals are in the global range.
     * @param bool              $rejectC0Controls          Reject C0 control chars U+0000-U+001F (RFC 5321 §4.1.2).
     * @param bool              $rejectC1Controls          Reject C1 control chars U+0080-U+009F (RFC 6530 §10.1).
     * @param bool              $applyNfcNormalization     Apply NFC Unicode normalization (RFC 6532 §3.1). Also accepts the invisible joiners U+200C and U+200D in an unquoted local part, as some scripts need them.
     * @param bool              $enforceLengthLimits       Enforce RFC 5321 §4.5.3.1 length limits.
     * @param bool              $includeDomainAscii        Emit punycode domain in output.
     * @param bool              $validateDisplayNamePhrase Enforce RFC 5322 §3.2.5 phrase syntax for unquoted display names (atext + WSP only).
     * @param bool              $strictIdna                Apply full IDNA2008 conformance on U-label domains (CONTEXTJ, Bidi rule, STD3, nontransitional mapping).
     * @param bool              $allowObsRoute             Accept RFC 5322 §4.4 obs-route source-route prefix inside angle-addr (e.g. `<@host1,@host2:user@host3>`); the route is captured and the real addr-spec is used ("accept and discard" per spec).
     * @param bool              $trimSingleAddressWhitespace Trim line breaks around a single address too, not only spaces and tabs.
     * @param bool              $strictMultiWhitespace     In a list, do not absorb whitespace inside an address (`local @domain`).
     * @param bool              $rejectTrailingDot         Reject `user@example.com.` instead of dropping the dot (RFC 5321 §4.1.2 Domain has none).
     * @param ?\Closure         $localPartNormalizer       Optional callback `fn(string $localPart, string $domain): string` invoked after local-part validation succeeds. The returned string replaces `local_part_parsed` in the output (and is re-quoted if needed). Typical uses: Gmail dot-insensitivity, `+tag` plus-addressing.
     * @param bool              $allowNameWithoutAngleAddr Accept a display name with no angle-addr (`John j@x.com`). RFC 5322 §3.4 name-addr requires `<…>`.
     * @param bool              $separatorEndsDomainLiteral After an error in a list, let a separator inside `[…]` end the bad entry. RFC 5322 §3.4.1 makes it content, so it is off in every preset.
     * @param bool|null         $allowTextAfterAddress     Let parseSingle() ignore text after the address (`a@b.com text`). When null, it does so with a deprecation notice; 4.0 rejects the text.
     * @param string|null       $lineBreakReplacement      What an accidental line break becomes: `' '` if it is between words, `''` if it is inside one (`user@exam\nple.com`). Null refuses it, except where whitespace separates addresses.
     */
    public function __construct(
        array $bannedChars = [],
        array $separators = [','],
        bool $useWhitespaceAsSeparator = true,
        ?LengthLimits $lengthLimits = null,
        array $allowedWhitespace = [' ', "\t", "\r", "\n"],
        bool $allowUtf8LocalPart = true,
        ?bool $allowObsLocalPart = null,
        bool $allowQuotedString = true,
        bool $validateQuotedContent = false,
        bool $rejectEmptyQuotedLocalPart = false,
        bool $allowUtf8Domain = true,
        bool $allowDomainLiteral = true,
        bool $requireFqdn = false,
        bool $validateIpGlobalRange = true,
        bool $rejectC0Controls = false,
        bool $rejectC1Controls = false,
        bool $applyNfcNormalization = false,
        bool $enforceLengthLimits = true,
        bool $includeDomainAscii = false,
        bool $validateDisplayNamePhrase = false,
        bool $strictIdna = false,
        bool $allowObsRoute = false,
        bool $trimSingleAddressWhitespace = false,
        bool $strictMultiWhitespace = false,
        bool $rejectTrailingDot = false,
        bool $detectConfusableDomain = false,
        ?\Closure $localPartNormalizer = null,
        bool $allowNameWithoutAngleAddr = true,
        bool $separatorEndsDomainLiteral = false,
        ?bool $allowTextAfterAddress = null,
        ?string $lineBreakReplacement = null
    ) {
        if (!in_array($lineBreakReplacement, [null, '', ' '], true)) {
            throw new \InvalidArgumentException("The line break replacement must be null, '' or ' '.");
        }
        $this->lineBreakReplacement = $lineBreakReplacement;
        $this->allowUtf8LocalPart = $allowUtf8LocalPart;
        $this->allowObsLocalPart = $allowObsLocalPart ?? false;
        $this->allowTextAfterAddress = $allowTextAfterAddress ?? false;
        if ($allowObsLocalPart === null) {
            $this->deferred['allowObsLocalPart'] = true;
        }
        if ($allowTextAfterAddress === null) {
            $this->deferred['allowTextAfterAddress'] = true;
        }
        $this->allowQuotedString = $allowQuotedString;
        $this->validateQuotedContent = $validateQuotedContent;
        $this->rejectEmptyQuotedLocalPart = $rejectEmptyQuotedLocalPart;
        $this->allowUtf8Domain = $allowUtf8Domain;
        $this->allowDomainLiteral = $allowDomainLiteral;
        $this->requireFqdn = $requireFqdn;
        $this->validateIpGlobalRange = $validateIpGlobalRange;
        $this->rejectC0Controls = $rejectC0Controls;
        $this->rejectC1Controls = $rejectC1Controls;
        $this->applyNfcNormalization = $applyNfcNormalization;
        $this->enforceLengthLimits = $enforceLengthLimits;
        $this->includeDomainAscii = $includeDomainAscii;
        $this->validateDisplayNamePhrase = $validateDisplayNamePhrase;
        $this->strictIdna = $strictIdna;
        $this->allowObsRoute = $allowObsRoute;
        $this->trimSingleAddressWhitespace = $trimSingleAddressWhitespace;
        $this->strictMultiWhitespace = $strictMultiWhitespace;
        $this->rejectTrailingDot = $rejectTrailingDot;
        $this->detectConfusableDomain = $detectConfusableDomain;
        $this->localPartNormalizer = $localPartNormalizer;
        $this->allowNameWithoutAngleAddr = $allowNameWithoutAngleAddr;
        $this->separatorEndsDomainLiteral = $separatorEndsDomainLiteral;
        foreach ($bannedChars as $char) {
            $this->bannedChars[$char] = true;
        }
        foreach ($separators as $sep) {
            $this->separators[$sep] = true;
        }
        $this->useWhitespaceAsSeparator = $useWhitespaceAsSeparator;
        $this->lengthLimits = $lengthLimits ?? LengthLimits::createDefault();
        foreach ($allowedWhitespace as $ws) {
            $this->allowedWhitespace[$ws] = true;
        }
    }

    /** @return array<string, bool> */
    public function getAllowedWhitespace(): array
    {
        return $this->allowedWhitespace;
    }

    /**
     * Whether the value of this rule is not applied yet: until 4.0, an address it
     * would reject is accepted with a deprecation notice. An option set explicitly
     * is never deferred.
     *
     * @internal
     */
    public function isDeferred(string $rule): bool
    {
        return isset($this->deferred[$rule]);
    }

    /**
     * Defers the rules of a preset that 3.9 did not apply.
     *
     * @param array<int, string> $rules
     */
    private static function deferring(array $rules, self $options): self
    {
        $options->deferred += array_fill_keys($rules, true);

        return $options;
    }

    // ===== RFC Preset Factory Methods =====

    /**
     * RFC 5321 Mailbox — strict ASCII-only, matching what SMTP servers must accept.
     *
     * Follows RFC 5321 §4.1.2 (Local-part), §4.1.3 (domain literals),
     * §4.5.3.1 (length limits), and §2.3.5 (FQDN). No obs-local-part, no UTF-8 in the address.
     *
     * 3.10 still accepts what UPGRADE.md lists under "Addresses that 4.0 rejects", with a notice: see isDeferred().
     */
    public static function rfc5321(): self
    {
        return self::deferring(['allowUtf8Domain', 'rejectTrailingDot', 'allowNameWithoutAngleAddr'], new self([], [','], true, null, [' ', "\t", "\r", "\n"], false, null, true, true, true, false, true, true, true, true, false, false, true, false, false, false, false, false, false, true, false, null, false));
    }

    /**
     * RFC 6531/6532 — full internationalized email (EAI), strictest validation.
     *
     * Extends RFC 5321 Mailbox per RFC 6531 §3.3 and RFC 6532 §3 (UTF-8 in
     * addr-spec and headers). Adds NFC normalization (RFC 6532 §3.1),
     * C1-control rejection (RFC 6530 §10.1), and punycode output for IDNs.
     */
    public static function rfc6531(): self
    {
        return self::deferring(['rejectTrailingDot', 'allowNameWithoutAngleAddr'], new self([], [','], true, null, [' ', "\t", "\r", "\n"], true, null, true, true, true, true, true, true, true, true, true, true, true, true, false, true, false, false, false, true, false, null, false));
    }

    /**
     * RFC 5322 addr-spec — recommended default for new code.
     *
     * ASCII only, except in names. A leading, trailing or doubled dot is rejected (§3.2.3 dot-atom; the
     * words of a §4.4 obs-local-part are not empty either). rfc2822() and
     * `->withAllowObsLocalPart(true)` accept them.
     */
    public static function rfc5322(): self
    {
        return self::deferring(['allowUtf8Domain', 'rejectTrailingDot', 'allowNameWithoutAngleAddr'], new self([], [','], true, null, [' ', "\t", "\r", "\n"], false, null, true, false, false, false, true, false, true, true, false, false, true, false, false, false, true, false, false, true, false, null, false));
    }

    /**
     * RFC 2822 — maximum compatibility with older software.
     *
     * Like rfc5322(), but accepts dots anywhere in the local part, C0 controls, a
     * trailing dot after the domain, and a name without angle brackets.
     */
    public static function rfc2822(): self
    {
        return self::deferring(['allowUtf8Domain'], new self([], [','], true, null, [' ', "\t", "\r", "\n"], false, true, true, false, false, false, true, false, true, false, false, false, true, false, false, false, true));
    }

    // ===== Fluent builders =====

    /** @param array<string> $bannedChars */
    public function withBannedChars($bannedChars): self
    {
        return $this->cloneWith(['bannedChars' => $bannedChars]);
    }

    /** @param array<string> $separators */
    public function withSeparators($separators): self
    {
        return $this->cloneWith(['separators' => $separators]);
    }

    /**
     * @param bool $value
     */
    public function withUseWhitespaceAsSeparator($value): self
    {
        return $this->cloneWith(['useWhitespaceAsSeparator' => $value]);
    }

    /**
     * @param \Email\LengthLimits $limits
     */
    public function withLengthLimits($limits): self
    {
        return $this->cloneWith(['lengthLimits' => $limits]);
    }

    /**
     * Set the whitespace characters treated as insignificant. Pass a subset to
     * enforce strictness, e.g. `[' ', "\t", "\n"]` to reject a lone CR.
     *
     * @param array<string> $chars
     */
    public function withAllowedWhitespace($chars): self
    {
        return $this->cloneWith(['allowedWhitespace' => $chars]);
    }

    /**
     * @param bool $value
     */
    public function withTrimSingleAddressWhitespace($value): self
    {
        return $this->cloneWith(['trimSingleAddressWhitespace' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withStrictMultiWhitespace($value): self
    {
        return $this->cloneWith(['strictMultiWhitespace' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withRejectTrailingDot($value): self
    {
        return $this->cloneWith(['rejectTrailingDot' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withDetectConfusableDomain($value): self
    {
        return $this->cloneWith(['detectConfusableDomain' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withAllowUtf8LocalPart($value): self
    {
        return $this->cloneWith(['allowUtf8LocalPart' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withAllowObsLocalPart($value): self
    {
        return $this->cloneWith(['allowObsLocalPart' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withAllowQuotedString($value): self
    {
        return $this->cloneWith(['allowQuotedString' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withValidateQuotedContent($value): self
    {
        return $this->cloneWith(['validateQuotedContent' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withRejectEmptyQuotedLocalPart($value): self
    {
        return $this->cloneWith(['rejectEmptyQuotedLocalPart' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withAllowUtf8Domain($value): self
    {
        return $this->cloneWith(['allowUtf8Domain' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withAllowDomainLiteral($value): self
    {
        return $this->cloneWith(['allowDomainLiteral' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withRequireFqdn($value): self
    {
        return $this->cloneWith(['requireFqdn' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withValidateIpGlobalRange($value): self
    {
        return $this->cloneWith(['validateIpGlobalRange' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withRejectC0Controls($value): self
    {
        return $this->cloneWith(['rejectC0Controls' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withRejectC1Controls($value): self
    {
        return $this->cloneWith(['rejectC1Controls' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withApplyNfcNormalization($value): self
    {
        return $this->cloneWith(['applyNfcNormalization' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withEnforceLengthLimits($value): self
    {
        return $this->cloneWith(['enforceLengthLimits' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withIncludeDomainAscii($value): self
    {
        return $this->cloneWith(['includeDomainAscii' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withValidateDisplayNamePhrase($value): self
    {
        return $this->cloneWith(['validateDisplayNamePhrase' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withStrictIdna($value): self
    {
        return $this->cloneWith(['strictIdna' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withAllowObsRoute($value): self
    {
        return $this->cloneWith(['allowObsRoute' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withAllowNameWithoutAngleAddr($value): self
    {
        return $this->cloneWith(['allowNameWithoutAngleAddr' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withSeparatorEndsDomainLiteral($value): self
    {
        return $this->cloneWith(['separatorEndsDomainLiteral' => $value]);
    }

    /**
     * @param bool $value
     */
    public function withAllowTextAfterAddress($value): self
    {
        return $this->cloneWith(['allowTextAfterAddress' => $value]);
    }

    /**
     * Patch accidental line breaks: `' '` puts a space there, `''` joins the text.
     * `''` does not join a line to an address that looks complete.
     *
     * @psalm-api
     */
    public function withLineBreakReplacement(?string $value): self
    {
        return $this->cloneWith(['lineBreakReplacement' => $value]);
    }

    /**
     * Supply a local-part normalizer callback, or `null` to clear any current one.
     *
     * The callback is invoked after local-part validation succeeds with
     * `fn(string $localPart, string $domain): string`. Its return value
     * replaces `local_part_parsed` in the output — typical uses are Gmail
     * dot-insensitivity (`john.doe` → `johndoe`) and plus-addressing
     * (`user+tag` → `user`), typically gated on the domain.
     *
     *   $opts = ParseOptions::rfc5322()->withLocalPartNormalizer(
     *       fn(string $local, string $domain): string =>
     *           $domain === 'gmail.com'
     *               ? strtolower(strstr(str_replace('.', '', $local), '+', true) ?: str_replace('.', '', $local))
     *               : $local,
     *   );
     * @param callable|null $normalizer
     */
    public function withLocalPartNormalizer($normalizer): self
    {
        return $this->cloneWith([
            'localPartNormalizer' => $normalizer === null ? null : \Closure::fromCallable($normalizer),
        ]);
    }

    /**
     * Build a new ParseOptions preserving every current value except those
     * listed in $overrides.
     *
     * @param array<string, mixed> $overrides
     */
    private function cloneWith(array $overrides): self
    {
        $get = function (string $name, $default) use ($overrides) {
            return $overrides[$name] ?? $default;
        };

        $copy = new self(
            $get('bannedChars', array_keys($this->bannedChars)),
            $get('separators', array_keys($this->separators)),
            $get('useWhitespaceAsSeparator', $this->useWhitespaceAsSeparator),
            $get('lengthLimits', $this->lengthLimits),
            $get('allowedWhitespace', array_keys($this->allowedWhitespace)),
            $get('allowUtf8LocalPart', $this->allowUtf8LocalPart),
            $get('allowObsLocalPart', $this->allowObsLocalPart),
            $get('allowQuotedString', $this->allowQuotedString),
            $get('validateQuotedContent', $this->validateQuotedContent),
            $get('rejectEmptyQuotedLocalPart', $this->rejectEmptyQuotedLocalPart),
            $get('allowUtf8Domain', $this->allowUtf8Domain),
            $get('allowDomainLiteral', $this->allowDomainLiteral),
            $get('requireFqdn', $this->requireFqdn),
            $get('validateIpGlobalRange', $this->validateIpGlobalRange),
            $get('rejectC0Controls', $this->rejectC0Controls),
            $get('rejectC1Controls', $this->rejectC1Controls),
            $get('applyNfcNormalization', $this->applyNfcNormalization),
            $get('enforceLengthLimits', $this->enforceLengthLimits),
            $get('includeDomainAscii', $this->includeDomainAscii),
            $get('validateDisplayNamePhrase', $this->validateDisplayNamePhrase),
            $get('strictIdna', $this->strictIdna),
            $get('allowObsRoute', $this->allowObsRoute),
            $get('trimSingleAddressWhitespace', $this->trimSingleAddressWhitespace),
            $get('strictMultiWhitespace', $this->strictMultiWhitespace),
            $get('rejectTrailingDot', $this->rejectTrailingDot),
            $get('detectConfusableDomain', $this->detectConfusableDomain),
            array_key_exists('localPartNormalizer', $overrides)
                ? $overrides['localPartNormalizer']
                : $this->localPartNormalizer,
            $get('allowNameWithoutAngleAddr', $this->allowNameWithoutAngleAddr),
            $get('separatorEndsDomainLiteral', $this->separatorEndsDomainLiteral),
            $get('allowTextAfterAddress', $this->allowTextAfterAddress),
            array_key_exists('lineBreakReplacement', $overrides)
                ? $overrides['lineBreakReplacement']
                : $this->lineBreakReplacement
        );
        $copy->deferred = array_diff_key($this->deferred, $overrides);

        return $copy;
    }

    // ===== Deprecated setters: notice since v3.10, removed in v4.0 =====

    /**
     * @deprecated v3.0 — Use constructor param or withBannedChars(). Removed in v4.0.
     * @param array<string> $bannedChars
     */
    public function setBannedChars($bannedChars): void
    {
        trigger_deprecation('mmucklo/email-parse', '3.10', 'ParseOptions::setBannedChars() is deprecated, use the constructor or withBannedChars(). It is removed in 4.0.');

        $this->bannedChars = [];
        foreach ($bannedChars as $char) {
            $this->bannedChars[$char] = true;
        }
    }

    /** @return array<string, bool> */
    public function getBannedChars(): array
    {
        return $this->bannedChars;
    }

    /**
     * @deprecated v3.0 — Use constructor param or withSeparators(). Removed in v4.0.
     * @param array<string> $separators
     */
    public function setSeparators($separators): void
    {
        trigger_deprecation('mmucklo/email-parse', '3.10', 'ParseOptions::setSeparators() is deprecated, use the constructor or withSeparators(). It is removed in 4.0.');

        $this->separators = [];
        foreach ($separators as $sep) {
            $this->separators[$sep] = true;
        }
    }

    /** @return array<string, bool> */
    public function getSeparators(): array
    {
        return $this->separators;
    }

    /** @deprecated v3.0 — Use constructor param or withUseWhitespaceAsSeparator(). Removed in v4.0.
     * @param bool $value */
    public function setUseWhitespaceAsSeparator($value): void
    {
        trigger_deprecation('mmucklo/email-parse', '3.10', 'ParseOptions::setUseWhitespaceAsSeparator() is deprecated, use the constructor or withUseWhitespaceAsSeparator(). It is removed in 4.0.');

        $this->useWhitespaceAsSeparator = $value;
    }

    public function getUseWhitespaceAsSeparator(): bool
    {
        return $this->useWhitespaceAsSeparator;
    }

    /** @deprecated v3.0 — Use constructor param or withLengthLimits(). Removed in v4.0.
     * @param \Email\LengthLimits $limits */
    public function setLengthLimits($limits): void
    {
        trigger_deprecation('mmucklo/email-parse', '3.10', 'ParseOptions::setLengthLimits() is deprecated, use the constructor or withLengthLimits(). It is removed in 4.0.');

        $this->lengthLimits = $limits;
    }

    public function getLengthLimits(): LengthLimits
    {
        return $this->lengthLimits;
    }

    /** @deprecated v3.0 — Construct a new LengthLimits and pass it. Removed in v4.0.
     * @param int $value */
    public function setMaxLocalPartLength($value): void
    {
        trigger_deprecation('mmucklo/email-parse', '3.10', 'ParseOptions::setMaxLocalPartLength() is deprecated, use withLengthLimits(new LengthLimits(...)). It is removed in 4.0.');

        $this->lengthLimits = new LengthLimits(
            $value,
            $this->lengthLimits->maxTotalLength,
            $this->lengthLimits->maxDomainLabelLength
        );
    }

    public function getMaxLocalPartLength(): int
    {
        return $this->lengthLimits->maxLocalPartLength;
    }

    /** @deprecated v3.0 — Construct a new LengthLimits and pass it. Removed in v4.0.
     * @param int $value */
    public function setMaxTotalLength($value): void
    {
        trigger_deprecation('mmucklo/email-parse', '3.10', 'ParseOptions::setMaxTotalLength() is deprecated, use withLengthLimits(new LengthLimits(...)). It is removed in 4.0.');

        $this->lengthLimits = new LengthLimits(
            $this->lengthLimits->maxLocalPartLength,
            $value,
            $this->lengthLimits->maxDomainLabelLength
        );
    }

    public function getMaxTotalLength(): int
    {
        return $this->lengthLimits->maxTotalLength;
    }

    /** @deprecated v3.0 — Construct a new LengthLimits and pass it. Removed in v4.0.
     * @param int $value */
    public function setMaxDomainLabelLength($value): void
    {
        trigger_deprecation('mmucklo/email-parse', '3.10', 'ParseOptions::setMaxDomainLabelLength() is deprecated, use withLengthLimits(new LengthLimits(...)). It is removed in 4.0.');

        $this->lengthLimits = new LengthLimits(
            $this->lengthLimits->maxLocalPartLength,
            $this->lengthLimits->maxTotalLength,
            $value
        );
    }

    public function getMaxDomainLabelLength(): int
    {
        return $this->lengthLimits->maxDomainLabelLength;
    }
}
