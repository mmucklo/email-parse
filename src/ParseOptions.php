<?php

namespace Email;

class ParseOptions
{
    /** @var array<string, bool> */
    private array $bannedChars = [];
    /** @var array<string, bool> */
    private array $separators = [];
    private bool $useWhitespaceAsSeparator;
    private LengthLimits $lengthLimits;
    /**
     * Whitespace characters treated as insignificant (folding/separators in
     * multi-address mode; trimmable). A whitespace character outside this set is
     * an invalid character. In single-address parsing, CR and LF count only as part
     * of a fold (CRLF before a space or tab, RFC 5322 §2.2.3), unless
     * trimSingleAddressWhitespace is on.
     *
     * @var array<string, bool>
     */
    private array $allowedWhitespace = [];
    /** RFC 5322 §4.4: dots anywhere in the local part, and quoted words joined to others. */
    public readonly bool $allowObsLocalPart;
    /** Whether parseSingle() ignores text after the address. */
    public readonly bool $allowTextAfterAddress;
    /** @var array<string, true> Rules that only raise a notice until 4.0, see isDeferred(). */
    private array $deferred = [];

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
     * @param bool              $detectConfusableDomain    Flag mixed-script / confusable (homograph) domains via the intl Spoofchecker — e.g. `аpple.com` with a Cyrillic `а`. Security policy, not RFC validity: the address stays valid; the result carries `domainIsSuspicious = true`. Single-script international domains (e.g. `почта.рф`) are not flagged.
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
        public readonly bool $allowUtf8LocalPart = true,
        ?bool $allowObsLocalPart = null,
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
        ?bool $allowTextAfterAddress = null,
        public readonly ?string $lineBreakReplacement = null,
    ) {
        if (!in_array($lineBreakReplacement, [null, '', ' '], true)) {
            throw new \InvalidArgumentException("The line break replacement must be null, '' or ' '.");
        }
        $this->allowObsLocalPart = $allowObsLocalPart ?? false;
        $this->allowTextAfterAddress = $allowTextAfterAddress ?? false;
        if ($allowObsLocalPart === null) {
            $this->deferred['allowObsLocalPart'] = true;
        }
        if ($allowTextAfterAddress === null) {
            $this->deferred['allowTextAfterAddress'] = true;
        }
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
        return self::deferring(['allowUtf8Domain', 'rejectTrailingDot', 'allowNameWithoutAngleAddr'], new self(
            allowUtf8LocalPart: false,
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
        ));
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
        return self::deferring(['rejectTrailingDot', 'allowNameWithoutAngleAddr'], new self(
            allowUtf8LocalPart: true,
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
        ));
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
        return self::deferring(['allowUtf8Domain', 'rejectTrailingDot', 'allowNameWithoutAngleAddr'], new self(
            allowUtf8LocalPart: false,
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
        ));
    }

    /**
     * RFC 2822 — maximum compatibility with older software.
     *
     * Like rfc5322(), but accepts dots anywhere in the local part, C0 controls, a
     * trailing dot after the domain, and a name without angle brackets.
     */
    public static function rfc2822(): self
    {
        return self::deferring(['allowUtf8Domain'], new self(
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
        ));
    }

    // ===== Fluent builders =====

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

    /** @psalm-api */
    public function withAllowTextAfterAddress(bool $value): self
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

        $copy = new self(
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
            allowTextAfterAddress:      $get('allowTextAfterAddress', $this->allowTextAfterAddress),
            lineBreakReplacement:       array_key_exists('lineBreakReplacement', $overrides)
                ? $overrides['lineBreakReplacement']
                : $this->lineBreakReplacement,
        );
        $copy->deferred = array_diff_key($this->deferred, $overrides);

        return $copy;
    }

    // ===== Deprecated setters: notice since v3.10, removed in v4.0 =====

    /**
     * @deprecated v3.0 — Use constructor param or withBannedChars(). Removed in v4.0.
     * @param array<string> $bannedChars
     */
    public function setBannedChars(array $bannedChars): void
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
    public function setSeparators(array $separators): void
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

    /** @deprecated v3.0 — Use constructor param or withUseWhitespaceAsSeparator(). Removed in v4.0. */
    public function setUseWhitespaceAsSeparator(bool $value): void
    {
        trigger_deprecation('mmucklo/email-parse', '3.10', 'ParseOptions::setUseWhitespaceAsSeparator() is deprecated, use the constructor or withUseWhitespaceAsSeparator(). It is removed in 4.0.');

        $this->useWhitespaceAsSeparator = $value;
    }

    public function getUseWhitespaceAsSeparator(): bool
    {
        return $this->useWhitespaceAsSeparator;
    }

    /** @deprecated v3.0 — Use constructor param or withLengthLimits(). Removed in v4.0. */
    public function setLengthLimits(LengthLimits $limits): void
    {
        trigger_deprecation('mmucklo/email-parse', '3.10', 'ParseOptions::setLengthLimits() is deprecated, use the constructor or withLengthLimits(). It is removed in 4.0.');

        $this->lengthLimits = $limits;
    }

    public function getLengthLimits(): LengthLimits
    {
        return $this->lengthLimits;
    }

    /** @deprecated v3.0 — Construct a new LengthLimits and pass it. Removed in v4.0. */
    public function setMaxLocalPartLength(int $value): void
    {
        trigger_deprecation('mmucklo/email-parse', '3.10', 'ParseOptions::setMaxLocalPartLength() is deprecated, use withLengthLimits(new LengthLimits(...)). It is removed in 4.0.');

        $this->lengthLimits = new LengthLimits(
            $value,
            $this->lengthLimits->maxTotalLength,
            $this->lengthLimits->maxDomainLabelLength,
        );
    }

    public function getMaxLocalPartLength(): int
    {
        return $this->lengthLimits->maxLocalPartLength;
    }

    /** @deprecated v3.0 — Construct a new LengthLimits and pass it. Removed in v4.0. */
    public function setMaxTotalLength(int $value): void
    {
        trigger_deprecation('mmucklo/email-parse', '3.10', 'ParseOptions::setMaxTotalLength() is deprecated, use withLengthLimits(new LengthLimits(...)). It is removed in 4.0.');

        $this->lengthLimits = new LengthLimits(
            $this->lengthLimits->maxLocalPartLength,
            $value,
            $this->lengthLimits->maxDomainLabelLength,
        );
    }

    public function getMaxTotalLength(): int
    {
        return $this->lengthLimits->maxTotalLength;
    }

    /** @deprecated v3.0 — Construct a new LengthLimits and pass it. Removed in v4.0. */
    public function setMaxDomainLabelLength(int $value): void
    {
        trigger_deprecation('mmucklo/email-parse', '3.10', 'ParseOptions::setMaxDomainLabelLength() is deprecated, use withLengthLimits(new LengthLimits(...)). It is removed in 4.0.');

        $this->lengthLimits = new LengthLimits(
            $this->lengthLimits->maxLocalPartLength,
            $this->lengthLimits->maxTotalLength,
            $value,
        );
    }

    public function getMaxDomainLabelLength(): int
    {
        return $this->lengthLimits->maxDomainLabelLength;
    }
}
