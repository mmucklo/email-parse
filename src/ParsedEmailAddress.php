<?php

namespace Email;

/**
 * Immutable value object representing a single parsed email address.
 *
 * Produced by {@see Parse::parseSingle()} and {@see Parse::parseMultiple()}.
 * Every field is also present in the legacy array output of {@see Parse::parse()};
 * callers preferring typed access with IDE autocomplete should use the new methods.
 */
final class ParsedEmailAddress implements \Stringable
{
    /**
     * @param string              $address           Canonical address, comments stripped (e.g. `"J Doe" <j@x.com>`).
     * @param string              $originalAddress   Raw address as given, comments included.
     * @param string              $simpleAddress     local-part@domain-part (no display name).
     * @param string              $name              Display name including surrounding quotes if quoted.
     * @param string              $nameParsed        Display name without quotes.
     * @param string              $localPart         Local-part including quotes if quoted.
     * @param string              $localPartParsed   Local-part without quotes.
     * @param string              $domain            Domain after `@` (may be Unicode / U-label). Empty when an IP literal is used.
     * @param ?string             $domainAscii       Punycode (A-label) domain when `ParseOptions::$includeDomainAscii` is `true`; else `null`.
     * @param string              $ip                IP address if a domain-literal `[IP]` was used; else empty string.
     * @param string              $domainPart        Domain or `[IP]` as it appears after the `@`.
     * @param bool                $invalid           `true` if the address failed validation.
     * @param ?string             $invalidReason     Human-readable failure reason; `null` if valid.
     * @param ?ParseErrorCode     $invalidReasonCode Structured failure code; `null` if valid.
     * @param array<int, string>  $comments          RFC 5322 comments extracted from the address.
     * @param ?string             $obsRoute          RFC 5322 §4.4 obs-route prefix if one was stripped from inside angle-addr (e.g. `@host1,@host2`); `null` otherwise. Only populated when {@see ParseOptions::$allowObsRoute} is enabled.
     */
    public function __construct(
        public readonly string $address,
        public readonly string $originalAddress,
        public readonly string $simpleAddress,
        public readonly string $name,
        public readonly string $nameParsed,
        public readonly string $localPart,
        public readonly string $localPartParsed,
        public readonly string $domain,
        public readonly ?string $domainAscii,
        public readonly string $ip,
        public readonly string $domainPart,
        public readonly bool $invalid,
        public readonly ?string $invalidReason,
        public readonly ?ParseErrorCode $invalidReasonCode,
        public readonly array $comments,
        public readonly ?string $obsRoute = null,
        public readonly bool $domainIsSuspicious = false,
    ) {
    }

    /**
     * Build from the array shape produced by {@see Parse::parse()}.
     *
     * @param array<string,mixed> $arr
     */
    public static function fromArray(array $arr): self
    {
        return new self(
            address:           $arr['address'],
            originalAddress:   $arr['original_address'],
            simpleAddress:     $arr['simple_address'],
            name:              $arr['name'],
            nameParsed:        $arr['name_parsed'],
            localPart:         $arr['local_part'],
            localPartParsed:   $arr['local_part_parsed'],
            domain:            $arr['domain'],
            domainAscii:       $arr['domain_ascii'],
            ip:                $arr['ip'],
            domainPart:        $arr['domain_part'],
            invalid:           $arr['invalid'],
            invalidReason:     $arr['invalid_reason'],
            invalidReasonCode: $arr['invalid_reason_code'],
            comments:          $arr['comments'],
            obsRoute:          $arr['obs_route'] ?? null,
            domainIsSuspicious: $arr['domain_is_suspicious'] ?? false,
        );
    }

    /**
     * Severity of the validation failure, derived from {@see $invalidReasonCode}.
     * Returns `null` when the address is valid (no failure to classify).
     *
     * Callers can use this to distinguish structural failures from policy
     * violations:
     *
     *   if ($parsed->invalid && $parsed->invalidSeverity() === ValidationSeverity::Warning) {
     *       // Well-formed but violates a configured rule — e.g. private-range IP
     *       // literal, non-FQDN domain, octet length over RFC 5321 §4.5.3.1.
     *       // Safe to accept in non-SMTP contexts.
     *   }
     */
    public function invalidSeverity(): ?ValidationSeverity
    {
        return $this->invalidReasonCode?->severity();
    }

    /**
     * Round-trip to the legacy array shape produced by {@see Parse::parse()}.
     * Field order matches the parser output so the result is compatible with
     * code that consumes the array-based API. `invalidReasonCode` is emitted
     * as a `ParseErrorCode` enum (or `null`); callers wanting the string form
     * should access `$result['invalid_reason_code']?->value`.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'address' => $this->address,
            'simple_address' => $this->simpleAddress,
            'original_address' => $this->originalAddress,
            'name' => $this->name,
            'name_parsed' => $this->nameParsed,
            'local_part' => $this->localPart,
            'local_part_parsed' => $this->localPartParsed,
            'domain_part' => $this->domainPart,
            'domain' => $this->domain,
            'domain_ascii' => $this->domainAscii,
            'ip' => $this->ip,
            'invalid' => $this->invalid,
            'invalid_reason' => $this->invalidReason,
            'invalid_reason_code' => $this->invalidReasonCode,
            'comments' => $this->comments,
            'obs_route' => $this->obsRoute,
            'domain_is_suspicious' => $this->domainIsSuspicious,
        ];
    }

    /**
     * JSON-encoded representation. Convenience wrapper over {@see toArray()}.
     * `ParseErrorCode` serializes to its backing string value under the default
     * enum-serialization rules.
     *
     * @param int $flags Flags passed through to `json_encode` (e.g. `JSON_PRETTY_PRINT`).
     */
    public function toJson(int $flags = 0): string
    {
        return (string) json_encode($this->toArray(), $flags | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Canonical RFC 5322 display form for the address.
     *
     * Rules:
     *   - Invalid addresses return the empty string.
     *   - No display name: returns `local@domain` (or `local@[IP]`).
     *   - With display name: returns `Name <local@domain>` or
     *     `"Display Name" <local@domain>` when the name or local-part contains
     *     characters that require quoting per RFC 5322 §3.2.4 / §3.2.5.
     *
     * Minimal quoting is applied: quotes are only added when the content
     * contains a character outside the atext set (for the local-part) or the
     * atext + WSP set (for the display-name phrase). This differs from
     * {@see $address} which preserves whichever form the parser observed in
     * the input.
     */
    public function canonical(): string
    {
        if ($this->invalid) {
            return '';
        }

        // localPartParsed keeps quoted-pairs escaped (RFC 5322 §3.2.4). A backslash
        // is only legal inside a quoted-string, so decode every pair to recover the
        // value before re-quoting; quoting the raw form would name another mailbox.
        $localValue = self::decodeQuotedPairs($this->localPartParsed);

        // An empty local part is only valid as an empty quoted-string (`""@domain`);
        // rendering it bare would produce `@domain`, which is invalid.
        if ($localValue === '') {
            $local = '""';
        } elseif (self::isAtextDotAtom($localValue)) {
            $local = $localValue;
        } else {
            $local = '"' . addcslashes($localValue, '"\\') . '"';
            // Quotes must not push an obs-local-part (`a.`) past RFC 5321 §4.5.3.1.
            if ((strlen($local) > 64 || strlen($local . '@' . $this->domainPart) > 254) && ($this->localPart[0] ?? '') !== '"') {
                $local = $this->localPart;
            }
        }

        $addrSpec = $local . '@' . $this->domainPart;

        if ($this->nameParsed === '') {
            return $addrSpec;
        }

        // Unless validateDisplayNamePhrase is on, a display name may carry a bare
        // backslash outside quotes, which is literal; decode only when every
        // backslash sits inside a quoted-string.
        $nameValue = self::hasUnquotedBackslash($this->name)
            ? $this->nameParsed
            : self::decodeQuotedPairs($this->nameParsed);

        $name = self::isPhraseAtoms($nameValue)
            ? $nameValue
            : '"' . addcslashes($nameValue, '"\\') . '"';

        return $name . ' <' . $addrSpec . '>';
    }

    /**
     * {@inheritDoc}
     *
     * Stringable: implicitly convertible to the address's simple form
     * (`local@domain-part`) for use in string contexts like logging and
     * templating. Invalid addresses stringify to the empty string.
     */
    public function __toString(): string
    {
        return $this->invalid ? '' : $this->simpleAddress;
    }

    /** RFC 5322 §3.2.1 quoted-pair: a backslash followed by any character stands for that character. */
    private static function decodeQuotedPairs(string $s): string
    {
        return str_contains($s, '\\') ? (string) preg_replace('/\\\\(.)/s', '$1', $s) : $s;
    }

    /** True when $raw has a backslash outside any quoted-string. */
    private static function hasUnquotedBackslash(string $raw): bool
    {
        $inQuote = false;
        $len = strlen($raw);
        for ($i = 0; $i < $len; $i++) {
            $c = $raw[$i];
            if ($c === '\\') {
                if (!$inQuote) {
                    return true;
                }
                $i++;
            } elseif ($c === '"') {
                $inQuote = !$inQuote;
            }
        }

        return false;
    }

    /**
     * True when the string conforms to RFC 5322 §3.2.3 dot-atom-text
     * (1*atext *("." 1*atext), atext per RFC 6532 §3.2) — i.e. can appear
     * unquoted in an addr-spec. The parser refuses a leading `/` or `|` outside quotes.
     */
    private static function isAtextDotAtom(string $s): bool
    {
        // RFC 6532 §3.2: atext includes UTF8-non-ascii, as far as the parser accepts
        // it unquoted.
        if (preg_match('/[^\x00-\x7F]/', $s) && preg_match(ParseContext::UTF8_NOT_ATEXT, $s) !== 0) {
            return false;
        }

        return (bool) preg_match(
            "/^(?![\\/|])[A-Za-z0-9!#\$%&'*+\\-\\/=?^_`{|}~\\x80-\\xFF]+(?:\\.[A-Za-z0-9!#\$%&'*+\\-\\/=?^_`{|}~\\x80-\\xFF]+)*\$/D",
            $s,
        );
    }

    /**
     * True when the string is a sequence of RFC 5322 §3.2.5 phrase atoms —
     * atext runs separated by single spaces — meaning no display-name quoting
     * is required. The parser refuses a leading `/` or `|` outside quotes.
     */
    private static function isPhraseAtoms(string $s): bool
    {
        return (bool) preg_match(
            "/^(?![\\/|])[A-Za-z0-9!#\$%&'*+\\-\\/=?^_`{|}~]+(?:[ \\t]+[A-Za-z0-9!#\$%&'*+\\-\\/=?^_`{|}~]+)*\$/D",
            $s,
        );
    }
}
