<?php

namespace Email;

class ParseOptions
{
    /** @var array<string, bool> */
    public readonly array $bannedChars;
    /** @var array<string, bool> */
    public readonly array $separators;
    public readonly bool $useWhitespaceAsSeparator;
    public readonly LengthLimits $lengthLimits;
    /**
     * Whitespace characters treated as insignificant (folding/separators in
     * multi-address mode; trimmable). A whitespace character outside this set is
     * an invalid character. In single-address parsing, CR and LF are always
     * rejected regardless of this set — a lone addr-spec has no line endings.
     *
     * @var array<string, bool>
     */
    public readonly array $allowedWhitespace;

    /**
     * Construct a parser configuration.
     *
     * The first five positional parameters preserve the v2.x / v3.0 signature for
     * backward compatibility. Every property is `readonly` (PHP 8.1) — configure a
     * new instance via the `withX()` fluent builders, which return a copy with the
     * change applied. (The deprecated mutating setters were removed in 4.0.)
     *
     * Default values match legacy (v2.x) parser behavior so `new ParseOptions()`
     * preserves existing call sites.
     *
     * @param array<string>     $bannedChars
     * @param array<string>     $separators
     * @param array<string>     $allowedWhitespace
     * @param LengthLimits|null $lengthLimits       Email length limits; RFC defaults when null.
     *
     * @param bool              $allowUtf8LocalPart        Allow UTF-8 in local-part (RFC 6531 §3.3, 6532 §3.2).
     * @param bool              $allowObsLocalPart         Allow obs-local-part (RFC 5322 §4.4): leading/trailing/consecutive dots.
     * @param bool              $allowQuotedString         Allow quoted-string local-part (RFC 5322 §3.2.4, 5321 §4.1.2).
     * @param bool              $validateQuotedContent     Validate quoted strings by RFC 5321 §4.1.2: qtext/quoted-pair rules, and a quoted string must be the whole local part (`"a".b` is rejected unless allowObsLocalPart).
     * @param bool              $rejectEmptyQuotedLocalPart Reject `""@domain` (RFC 5321 EID 5414).
     * @param bool              $allowUtf8Domain           Allow U-label domains (RFC 6531 §3.3, 5890/5891).
     * @param bool              $allowDomainLiteral        Allow `[IP]` / `[IPv6:addr]` (RFC 5321 §4.1.3).
     * @param bool              $requireFqdn               Require fully-qualified domain name (RFC 5321 §2.3.5).
     * @param bool              $validateIpGlobalRange     Validate IP literals are in the global range.
     * @param bool              $rejectC0Controls          Reject C0 control chars U+0000-U+001F (RFC 5321 §4.1.2).
     * @param bool              $rejectC1Controls          Reject C1 control chars U+0080-U+009F (RFC 6530 §10.1, 6532 §3.2).
     * @param bool              $applyNfcNormalization     Apply NFC Unicode normalization (RFC 6532 §3.1).
     * @param bool              $enforceLengthLimits       Enforce RFC 5321 §4.5.3.1 length limits.
     * @param bool              $includeDomainAscii        Emit punycode domain in output.
     * @param bool              $validateDisplayNamePhrase Enforce RFC 5322 §3.2.5 phrase syntax for unquoted display names (atext + WSP only).
     * @param bool              $strictIdna                Apply full IDNA2008 conformance on U-label domains (CONTEXTJ/O, Bidi rule, STD3, nontransitional mapping).
     * @param bool              $allowObsRoute             Accept RFC 5322 §4.4 obs-route source-route prefix inside angle-addr (e.g. `<@host1,@host2:user@host3>`); the route is captured and the real addr-spec is used ("accept and discard" per spec).
     * @param bool              $detectConfusableDomain    Flag mixed-script / confusable (homograph) domains via the intl Spoofchecker — e.g. `аpple.com` with a Cyrillic `а`. Security policy, not RFC validity: the address stays valid; the result carries `domainIsSuspicious = true`. Single-script international domains (e.g. `почта.рф`) are not flagged.
     * @param ?\Closure         $localPartNormalizer       Optional callback `fn(string $localPart, string $domain): string` invoked after local-part validation succeeds. The returned string replaces `local_part_parsed` in the output (and is re-quoted if needed). Typical uses: Gmail dot-insensitivity, `+tag` plus-addressing.
     * @param bool              $allowNameWithoutAngleAddr Accept a display name with no angle-addr (`John j@x.com`). RFC 5322 §3.4 name-addr requires `<…>`.
     * @param bool              $separatorEndsDomainLiteral After an error in a list, let a separator inside `[…]` end the bad entry. RFC 5322 §3.4.1 makes it content, so it is off in every preset.
     */
    public function __construct(
        array $bannedChars = [],
        array $separators = [','],
        bool $useWhitespaceAsSeparator = true,
        ?LengthLimits $lengthLimits = null,
        array $allowedWhitespace = [' ', "\t", "\r", "\n"],
        public readonly bool $allowUtf8LocalPart = true,
        public readonly bool $allowObsLocalPart = false,
        public readonly bool $allowQuotedString = true,
        public readonly bool $validateQuotedContent = false,
        public readonly bool $rejectEmptyQuotedLocalPart = false,
        public readonly bool $allowUtf8Domain = true,
        public readonly bool $allowDomainLiteral = true,
        public readonly bool $requireFqdn = false,
        public readonly bool $validateIpGlobalRange = true,
        public readonly bool $rejectC0Controls = false,
        public readonly bool $rejectC1Controls = false,
        public readonly bool $applyNfcNormalization = false,
        public readonly bool $enforceLengthLimits = true,
        public readonly bool $includeDomainAscii = false,
        public readonly bool $validateDisplayNamePhrase = false,
        public readonly bool $strictIdna = false,
        public readonly bool $allowObsRoute = false,
        public readonly bool $trimSingleAddressWhitespace = false,
        public readonly bool $strictMultiWhitespace = false,
        public readonly bool $rejectTrailingDot = false,
        public readonly bool $detectConfusableDomain = false,
        public readonly ?\Closure $localPartNormalizer = null,
        public readonly bool $allowNameWithoutAngleAddr = true,
        public readonly bool $separatorEndsDomainLiteral = false,
    ) {
        // Build the character lookup maps once and assign to the readonly
        // properties (readonly forbids the incremental $this->x[$k] = ... writes).
        $bannedMap = [];
        foreach ($bannedChars as $char) {
            $bannedMap[$char] = true;
        }
        $this->bannedChars = $bannedMap;

        $separatorMap = [];
        foreach ($separators as $sep) {
            $separatorMap[$sep] = true;
        }
        $this->separators = $separatorMap;

        $this->useWhitespaceAsSeparator = $useWhitespaceAsSeparator;
        $this->lengthLimits = $lengthLimits ?? LengthLimits::createDefault();

        $whitespaceMap = [];
        foreach ($allowedWhitespace as $ws) {
            $whitespaceMap[$ws] = true;
        }
        $this->allowedWhitespace = $whitespaceMap;
    }

    /**
     * @deprecated 4.0 Read the public readonly `$allowedWhitespace` property directly. Removed in 5.0.
     * @return array<string, bool>
     */
    public function getAllowedWhitespace(): array
    {
        trigger_deprecation('mmucklo/email-parse', '4.0', 'ParseOptions::getAllowedWhitespace() is deprecated, read the $allowedWhitespace property instead. It is removed in 5.0.');

        return $this->allowedWhitespace;
    }

    // ===== RFC Preset Factory Methods =====

    /**
     * RFC 5321 Mailbox — strict ASCII-only, matching what SMTP servers must accept.
     *
     * Follows RFC 5321 §4.1.2 (Local-part), §4.1.3 (domain literals),
     * §4.5.3.1 (length limits), and §2.3.5 (FQDN). No obs-local-part, no UTF-8.
     */
    public static function rfc5321(): self
    {
        return new self(
            allowUtf8LocalPart: false,
            allowObsLocalPart: false,
            allowQuotedString: true,
            validateQuotedContent: true,
            rejectEmptyQuotedLocalPart: true,
            allowUtf8Domain: false,
            allowDomainLiteral: true,
            requireFqdn: true,
            validateIpGlobalRange: true,
            rejectC0Controls: true,
            rejectC1Controls: false,
            applyNfcNormalization: false,
            enforceLengthLimits: true,
            includeDomainAscii: false,
            rejectTrailingDot: true,
            allowNameWithoutAngleAddr: false,
        );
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
        return new self(
            allowUtf8LocalPart: true,
            allowObsLocalPart: false,
            allowQuotedString: true,
            validateQuotedContent: true,
            rejectEmptyQuotedLocalPart: true,
            allowUtf8Domain: true,
            allowDomainLiteral: true,
            requireFqdn: true,
            validateIpGlobalRange: true,
            rejectC0Controls: true,
            rejectC1Controls: true,
            applyNfcNormalization: true,
            enforceLengthLimits: true,
            includeDomainAscii: true,
            strictIdna: true,
            rejectTrailingDot: true,
            allowNameWithoutAngleAddr: false,
        );
    }

    /**
     * RFC 5322 addr-spec — recommended default for new code.
     *
     * Enforces dot-atom local-part structure per §3.2.3 (`1*atext *("." 1*atext)`):
     * a leading, trailing, or consecutive dot is rejected. This matches the actual
     * obs-local-part ABNF (§4.4: `word *("." word)`, words non-empty) — obs-local-part
     * never permitted empty words either. For the maximally permissive dot placement
     * some legacy systems emit, use rfc2822() or `->withAllowObsLocalPart(true)`.
     * ASCII only; no UTF-8 in local-part or domain.
     */
    public static function rfc5322(): self
    {
        return new self(
            allowUtf8LocalPart: false,
            allowObsLocalPart: false,
            allowQuotedString: true,
            validateQuotedContent: false,
            rejectEmptyQuotedLocalPart: false,
            allowUtf8Domain: false,
            allowDomainLiteral: true,
            requireFqdn: false,
            validateIpGlobalRange: true,
            rejectC0Controls: true,
            rejectC1Controls: false,
            applyNfcNormalization: false,
            enforceLengthLimits: true,
            includeDomainAscii: false,
            allowObsRoute: true,
            rejectTrailingDot: true,
            allowNameWithoutAngleAddr: false,
        );
    }

    /**
     * RFC 2822 — maximum compatibility with older software.
     *
     * Like rfc5322() but also permits C0 controls, which were not explicitly
     * prohibited by RFC 2822. Use only when accepting addresses from very old
     * or non-conforming systems.
     */
    public static function rfc2822(): self
    {
        return new self(
            allowUtf8LocalPart: false,
            allowObsLocalPart: true,
            allowQuotedString: true,
            validateQuotedContent: false,
            rejectEmptyQuotedLocalPart: false,
            allowUtf8Domain: false,
            allowDomainLiteral: true,
            requireFqdn: false,
            validateIpGlobalRange: true,
            rejectC0Controls: false,
            rejectC1Controls: false,
            applyNfcNormalization: false,
            enforceLengthLimits: true,
            includeDomainAscii: false,
            allowObsRoute: true,
        );
    }

    // ===== Fluent builders =====
    //
    // Every property is readonly, so nothing can be reassigned in place. Each
    // `withX()` method returns a new ParseOptions instance with the single field
    // replaced and every other field preserved; this is the only way to derive
    // a differently-configured instance.

    /** @param array<string> $bannedChars */
    public function withBannedChars(array $bannedChars): self
    {
        return $this->cloneWith(['bannedChars' => $bannedChars]);
    }

    /** @param array<string> $separators */
    public function withSeparators(array $separators): self
    {
        return $this->cloneWith(['separators' => $separators]);
    }

    public function withUseWhitespaceAsSeparator(bool $value): self
    {
        return $this->cloneWith(['useWhitespaceAsSeparator' => $value]);
    }

    public function withLengthLimits(LengthLimits $limits): self
    {
        return $this->cloneWith(['lengthLimits' => $limits]);
    }

    /**
     * Set the whitespace characters treated as insignificant. Pass a subset to
     * enforce strictness, e.g. `[' ', "\t", "\n"]` to reject a lone CR.
     *
     * @param array<string> $chars
     */
    public function withAllowedWhitespace(array $chars): self
    {
        return $this->cloneWith(['allowedWhitespace' => $chars]);
    }

    public function withTrimSingleAddressWhitespace(bool $value): self
    {
        return $this->cloneWith(['trimSingleAddressWhitespace' => $value]);
    }

    public function withStrictMultiWhitespace(bool $value): self
    {
        return $this->cloneWith(['strictMultiWhitespace' => $value]);
    }

    public function withRejectTrailingDot(bool $value): self
    {
        return $this->cloneWith(['rejectTrailingDot' => $value]);
    }

    public function withDetectConfusableDomain(bool $value): self
    {
        return $this->cloneWith(['detectConfusableDomain' => $value]);
    }

    public function withAllowUtf8LocalPart(bool $value): self
    {
        return $this->cloneWith(['allowUtf8LocalPart' => $value]);
    }

    public function withAllowObsLocalPart(bool $value): self
    {
        return $this->cloneWith(['allowObsLocalPart' => $value]);
    }

    public function withAllowQuotedString(bool $value): self
    {
        return $this->cloneWith(['allowQuotedString' => $value]);
    }

    public function withValidateQuotedContent(bool $value): self
    {
        return $this->cloneWith(['validateQuotedContent' => $value]);
    }

    public function withRejectEmptyQuotedLocalPart(bool $value): self
    {
        return $this->cloneWith(['rejectEmptyQuotedLocalPart' => $value]);
    }

    public function withAllowUtf8Domain(bool $value): self
    {
        return $this->cloneWith(['allowUtf8Domain' => $value]);
    }

    public function withAllowDomainLiteral(bool $value): self
    {
        return $this->cloneWith(['allowDomainLiteral' => $value]);
    }

    public function withRequireFqdn(bool $value): self
    {
        return $this->cloneWith(['requireFqdn' => $value]);
    }

    public function withValidateIpGlobalRange(bool $value): self
    {
        return $this->cloneWith(['validateIpGlobalRange' => $value]);
    }

    public function withRejectC0Controls(bool $value): self
    {
        return $this->cloneWith(['rejectC0Controls' => $value]);
    }

    public function withRejectC1Controls(bool $value): self
    {
        return $this->cloneWith(['rejectC1Controls' => $value]);
    }

    public function withApplyNfcNormalization(bool $value): self
    {
        return $this->cloneWith(['applyNfcNormalization' => $value]);
    }

    public function withEnforceLengthLimits(bool $value): self
    {
        return $this->cloneWith(['enforceLengthLimits' => $value]);
    }

    public function withIncludeDomainAscii(bool $value): self
    {
        return $this->cloneWith(['includeDomainAscii' => $value]);
    }

    public function withValidateDisplayNamePhrase(bool $value): self
    {
        return $this->cloneWith(['validateDisplayNamePhrase' => $value]);
    }

    public function withStrictIdna(bool $value): self
    {
        return $this->cloneWith(['strictIdna' => $value]);
    }

    public function withAllowObsRoute(bool $value): self
    {
        return $this->cloneWith(['allowObsRoute' => $value]);
    }

    /** @psalm-api */
    public function withAllowNameWithoutAngleAddr(bool $value): self
    {
        return $this->cloneWith(['allowNameWithoutAngleAddr' => $value]);
    }

    /** @psalm-api */
    public function withSeparatorEndsDomainLiteral(bool $value): self
    {
        return $this->cloneWith(['separatorEndsDomainLiteral' => $value]);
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
     */
    public function withLocalPartNormalizer(?callable $normalizer): self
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
        $get = fn (string $name, mixed $default): mixed => $overrides[$name] ?? $default;

        return new self(
            bannedChars:                $get('bannedChars', array_keys($this->bannedChars)),
            separators:                 $get('separators', array_keys($this->separators)),
            useWhitespaceAsSeparator:   $get('useWhitespaceAsSeparator', $this->useWhitespaceAsSeparator),
            lengthLimits:               $get('lengthLimits', $this->lengthLimits),
            allowedWhitespace:          $get('allowedWhitespace', array_keys($this->allowedWhitespace)),
            allowUtf8LocalPart:         $get('allowUtf8LocalPart', $this->allowUtf8LocalPart),
            allowObsLocalPart:          $get('allowObsLocalPart', $this->allowObsLocalPart),
            allowQuotedString:          $get('allowQuotedString', $this->allowQuotedString),
            validateQuotedContent:      $get('validateQuotedContent', $this->validateQuotedContent),
            rejectEmptyQuotedLocalPart: $get('rejectEmptyQuotedLocalPart', $this->rejectEmptyQuotedLocalPart),
            allowUtf8Domain:            $get('allowUtf8Domain', $this->allowUtf8Domain),
            allowDomainLiteral:         $get('allowDomainLiteral', $this->allowDomainLiteral),
            requireFqdn:                $get('requireFqdn', $this->requireFqdn),
            validateIpGlobalRange:      $get('validateIpGlobalRange', $this->validateIpGlobalRange),
            rejectC0Controls:           $get('rejectC0Controls', $this->rejectC0Controls),
            rejectC1Controls:           $get('rejectC1Controls', $this->rejectC1Controls),
            applyNfcNormalization:      $get('applyNfcNormalization', $this->applyNfcNormalization),
            enforceLengthLimits:        $get('enforceLengthLimits', $this->enforceLengthLimits),
            includeDomainAscii:         $get('includeDomainAscii', $this->includeDomainAscii),
            validateDisplayNamePhrase:  $get('validateDisplayNamePhrase', $this->validateDisplayNamePhrase),
            strictIdna:                 $get('strictIdna', $this->strictIdna),
            allowObsRoute:              $get('allowObsRoute', $this->allowObsRoute),
            trimSingleAddressWhitespace: $get('trimSingleAddressWhitespace', $this->trimSingleAddressWhitespace),
            strictMultiWhitespace:      $get('strictMultiWhitespace', $this->strictMultiWhitespace),
            rejectTrailingDot:          $get('rejectTrailingDot', $this->rejectTrailingDot),
            detectConfusableDomain:     $get('detectConfusableDomain', $this->detectConfusableDomain),
            localPartNormalizer:        array_key_exists('localPartNormalizer', $overrides)
                ? $overrides['localPartNormalizer']
                : $this->localPartNormalizer,
            allowNameWithoutAngleAddr:  $get('allowNameWithoutAngleAddr', $this->allowNameWithoutAngleAddr),
            separatorEndsDomainLiteral: $get('separatorEndsDomainLiteral', $this->separatorEndsDomainLiteral),
        );
    }

    // ===== Accessors for the state fields =====
    //
    // The four getters below duplicate the public readonly properties they
    // return; they are @deprecated in 4.0 (read the property) and removed in 5.0.
    // The getMax*Length() helpers further down are not duplicates — they reach
    // into $lengthLimits — and remain supported.

    /**
     * @deprecated 4.0 Read the public readonly `$bannedChars` property directly. Removed in 5.0.
     * @return array<string, bool>
     */
    public function getBannedChars(): array
    {
        trigger_deprecation('mmucklo/email-parse', '4.0', 'ParseOptions::getBannedChars() is deprecated, read the $bannedChars property instead. It is removed in 5.0.');

        return $this->bannedChars;
    }

    /**
     * @deprecated 4.0 Read the public readonly `$separators` property directly. Removed in 5.0.
     * @return array<string, bool>
     */
    public function getSeparators(): array
    {
        trigger_deprecation('mmucklo/email-parse', '4.0', 'ParseOptions::getSeparators() is deprecated, read the $separators property instead. It is removed in 5.0.');

        return $this->separators;
    }

    /**
     * @deprecated 4.0 Read the public readonly `$useWhitespaceAsSeparator` property directly. Removed in 5.0.
     */
    public function getUseWhitespaceAsSeparator(): bool
    {
        trigger_deprecation('mmucklo/email-parse', '4.0', 'ParseOptions::getUseWhitespaceAsSeparator() is deprecated, read the $useWhitespaceAsSeparator property instead. It is removed in 5.0.');

        return $this->useWhitespaceAsSeparator;
    }

    /**
     * @deprecated 4.0 Read the public readonly `$lengthLimits` property directly. Removed in 5.0.
     */
    public function getLengthLimits(): LengthLimits
    {
        trigger_deprecation('mmucklo/email-parse', '4.0', 'ParseOptions::getLengthLimits() is deprecated, read the $lengthLimits property instead. It is removed in 5.0.');

        return $this->lengthLimits;
    }

    public function getMaxLocalPartLength(): int
    {
        return $this->lengthLimits->maxLocalPartLength;
    }

    public function getMaxTotalLength(): int
    {
        return $this->lengthLimits->maxTotalLength;
    }

    public function getMaxDomainLabelLength(): int
    {
        return $this->lengthLimits->maxDomainLabelLength;
    }
}
