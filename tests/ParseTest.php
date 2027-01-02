<?php

namespace Email\Tests;

require_once __DIR__.'/../vendor/autoload.php';
require_once __DIR__.'/../src/Parse.php';

use Email\LengthLimits;
use Email\Parse;
use Email\ParseErrorCode;
use Email\ParseOptions;
use Psr\Log\AbstractLogger;

class ParseTest extends \PHPUnit\Framework\TestCase
{
    /**
     * Map old rfc_mode + allow_smtputf8 YAML test options to new ParseOptions properties.
     */
    private function buildOptions(array $test): ParseOptions
    {
        $separators = $test['separators'] ?? [',', ';'];
        $useWhitespaceAsSeparator = $test['use_whitespace_as_separator'] ?? true;

        $lengthLimits = null;
        if (isset($test['use_relaxed_limits']) && $test['use_relaxed_limits']) {
            $lengthLimits = \Email\LengthLimits::createRelaxed();
        } elseif (isset($test['max_local_part_length']) || isset($test['max_total_length']) || isset($test['max_domain_label_length'])) {
            $lengthLimits = new \Email\LengthLimits(
                $test['max_local_part_length'] ?? 64,
                $test['max_total_length'] ?? 254,
                $test['max_domain_label_length'] ?? 63
            );
        }

        $rfcMode = $test['rfc_mode'] ?? 'legacy';
        $allowSmtpUtf8 = $test['allow_smtputf8'] ?? true;
        $includeDomainAscii = $test['include_domain_ascii'] ?? false;

        // Start from the matching factory preset, then override via fluent builders.
        switch ($rfcMode) {
            case 'strict_intl':
                $options = ParseOptions::rfc6531()
                    // rfc6531() enforces FQDN; old STRICT_INTL didn't
                    ->withRequireFqdn(false)
                    // rfc6531() validates quoted content; old code didn't
                    ->withValidateQuotedContent(false)
                    ->withRejectEmptyQuotedLocalPart(false);

                break;

            case 'strict_ascii':
            case 'strict':
                $options = ParseOptions::rfc5321()
                    ->withRequireFqdn(false)
                    ->withValidateQuotedContent(false)
                    ->withRejectEmptyQuotedLocalPart(false)
                    // Old STRICT mode: allow_smtputf8 test flag controlled UTF-8 acceptance
                    ->withAllowUtf8LocalPart($allowSmtpUtf8)
                    ->withAllowUtf8Domain($allowSmtpUtf8)
                    // Old strict mode skipped IP global-range check (bug #4)
                    ->withValidateIpGlobalRange(false);

                break;

            case 'normal':
                // rfc5322() has allowUtf8LocalPart=false; old NORMAL deferred UTF-8
                // to the SMTPUTF8 gate, so map via allow_smtputf8.
                $options = ParseOptions::rfc5322()
                    ->withAllowUtf8LocalPart($allowSmtpUtf8)
                    ->withAllowUtf8Domain($allowSmtpUtf8);

                break;

            case 'relaxed':
                $options = ParseOptions::rfc2822()
                    ->withAllowUtf8LocalPart($allowSmtpUtf8)
                    ->withAllowUtf8Domain($allowSmtpUtf8);

                break;

            case 'legacy':
            default:
                $options = new ParseOptions(
                    ['%', '!'],
                    $separators,
                    $useWhitespaceAsSeparator,
                    $lengthLimits,
                );
                if (!$allowSmtpUtf8) {
                    $options = $options
                        ->withAllowUtf8LocalPart(false)
                        ->withAllowUtf8Domain(false);
                }

                return $options->withIncludeDomainAscii($includeDomainAscii)
                    ->withAllowTextAfterAddress($test['allow_text_after_address'] ?? false);
        }

        // For non-legacy modes, apply banned chars, separators, length limits.
        $options = $options
            ->withBannedChars(['%', '!'])
            ->withSeparators($separators)
            ->withUseWhitespaceAsSeparator($useWhitespaceAsSeparator)
            ->withIncludeDomainAscii($includeDomainAscii);
        if ($lengthLimits !== null) {
            $options = $options->withLengthLimits($lengthLimits);
        }

        return $options->withAllowTextAfterAddress($test['allow_text_after_address'] ?? false);
    }

    public function testParseEmailAddresses()
    {
        $yaml = file_get_contents(__DIR__.'/testspec.yml');
        $this->assertNotFalse($yaml, 'testspec.yml must be readable');
        $tests = \Symfony\Component\Yaml\Yaml::parse($yaml);

        foreach ($tests as $testIndex => $test) {
            $emails = $test['emails'];
            $multiple = $test['multiple'];
            $expected = $test['result'];

            $options = $this->buildOptions($test);
            $parser = new Parse(null, $options);
            // Drive the typed API (not the deprecated parse()); toArray() reproduces
            // the legacy array shape the fixtures assert against.
            $actual = $multiple
                ? $parser->parseMultiple($emails)->toArray()
                : $parser->parseSingle($emails)->toArray();

            // YAML tests written before ParseErrorCode landed omit `invalid_reason_code`.
            // Reconcile: where the expected entry doesn't mention the key, strip it from
            // the actual output so existing tests pass unchanged. Where the expected
            // entry DOES specify it, resolve the YAML string to a ParseErrorCode enum
            // and compare normally.
            [$expected, $actual] = $this->alignReasonCode($expected, $actual, $multiple);

            $this->assertSame(
                $expected,
                $actual,
                "Test case #{$testIndex}: {$emails}"
            );
        }
    }

    /**
     * @param  array<string,mixed>               $expected
     * @param  array<string,mixed>               $actual
     * @return array{0: array<string,mixed>, 1: array<string,mixed>}
     */
    private function alignReasonCode(array $expected, array $actual, bool $multiple): array
    {
        if ($multiple) {
            foreach ($expected['email_addresses'] as $i => $addr) {
                [$expected['email_addresses'][$i], $actual['email_addresses'][$i]] =
                    $this->alignReasonCodeOne($addr, $actual['email_addresses'][$i]);
            }

            return [$expected, $actual];
        }

        return $this->alignReasonCodeOne($expected, $actual);
    }

    /**
     * @param  array<string,mixed>               $expected
     * @param  array<string,mixed>               $actual
     * @return array{0: array<string,mixed>, 1: array<string,mixed>}
     */
    private function alignReasonCodeOne(array $expected, array $actual): array
    {
        if (!array_key_exists('invalid_reason_code', $expected)) {
            unset($actual['invalid_reason_code']);
        } elseif (is_string($expected['invalid_reason_code'])) {
            $expected['invalid_reason_code'] = \Email\ParseErrorCode::from($expected['invalid_reason_code']);
        }

        // obs_route — same opt-in pattern: existing YAML entries omit it; new
        // tests can assert it by adding the key. When expected doesn't specify,
        // strip from actual so pre-obs-route YAML tests pass unchanged.
        if (!array_key_exists('obs_route', $expected)) {
            unset($actual['obs_route']);
        }

        // domain_is_suspicious — same opt-in pattern (detectConfusableDomain).
        if (!array_key_exists('domain_is_suspicious', $expected)) {
            unset($actual['domain_is_suspicious']);
        }

        return [$expected, $actual];
    }

    public function testParseSingleReturnsTypedObject(): void
    {
        $result = (new Parse())->parseSingle('john@example.com');
        $this->assertInstanceOf(\Email\ParsedEmailAddress::class, $result);
        $this->assertSame('john', $result->localPart);
        $this->assertSame('example.com', $result->domain);
        $this->assertFalse($result->invalid);
        $this->assertNull($result->invalidReason);
        $this->assertNull($result->invalidReasonCode);
    }

    public function testParseSingleInvalidCarriesErrorCode(): void
    {
        $result = (new Parse())->parseSingle('foo@bar@baz.com');
        $this->assertTrue($result->invalid);
        $this->assertSame(\Email\ParseErrorCode::MultipleAtSymbols, $result->invalidReasonCode);
    }

    public function testParseMultipleReturnsTypedResult(): void
    {
        $result = (new Parse())->parseMultiple('a@a.com, b@b.com');
        $this->assertInstanceOf(\Email\ParseResult::class, $result);
        $this->assertTrue($result->success);
        $this->assertNull($result->reason);
        $this->assertCount(2, $result->emailAddresses);
        $this->assertInstanceOf(\Email\ParsedEmailAddress::class, $result->emailAddresses[0]);
        $this->assertSame('a', $result->emailAddresses[0]->localPart);
        $this->assertSame('b.com', $result->emailAddresses[1]->domain);
    }

    public function testParseMultipleFailureCarriesReason(): void
    {
        $result = (new Parse())->parseMultiple('a@a.com, not-an-email');
        $this->assertFalse($result->success);
        $this->assertNotNull($result->reason);
        $this->assertTrue($result->emailAddresses[1]->invalid);
    }

    public function testParsedEmailAddressCommentsAreExtracted(): void
    {
        $result = (new Parse())->parseSingle('user@example.com (home)');
        $this->assertSame(['home'], $result->comments);
    }

    public function testFluentBuilderReturnsNewInstance(): void
    {
        $a = ParseOptions::rfc5322();
        $b = $a->withRequireFqdn(true);
        $this->assertNotSame($a, $b);
        $this->assertFalse($a->requireFqdn);
        $this->assertTrue($b->requireFqdn);
    }

    public function testFluentBuilderPreservesOtherFields(): void
    {
        $opts = ParseOptions::rfc6531()
            ->withRequireFqdn(false)
            ->withAllowUtf8LocalPart(false)
            ->withBannedChars(['%']);
        $this->assertFalse($opts->requireFqdn);
        $this->assertFalse($opts->allowUtf8LocalPart);
        $this->assertTrue($opts->allowUtf8Domain);        // preserved from rfc6531()
        $this->assertTrue($opts->applyNfcNormalization);  // preserved
        $this->assertTrue($opts->includeDomainAscii);     // preserved
        $this->assertSame(['%' => true], $opts->getBannedChars());
    }

    public function testReadonlyRulePropertiesRejectDirectMutation(): void
    {
        $opts = new ParseOptions();
        $this->expectException(\Error::class);
        /** @phpstan-ignore-next-line — intentionally mutating a readonly property to assert it throws */
        $opts->requireFqdn = true;
    }

    public function testDisplayNamePhraseValidationAcceptsAtext(): void
    {
        $opts = (new ParseOptions())->withValidateDisplayNamePhrase(true);
        $result = (new Parse(null, $opts))->parseSingle('John Doe <john@example.com>');
        $this->assertFalse($result->invalid);
    }

    public function testDisplayNamePhraseValidationRejectsNonAtext(): void
    {
        // A UTF-8 character in an unquoted display name violates RFC 5322 §3.2.5 phrase.
        $opts = (new ParseOptions())->withValidateDisplayNamePhrase(true);
        $result = (new Parse(null, $opts))->parseSingle('Jöhn <john@example.com>');
        $this->assertTrue($result->invalid);
        $this->assertSame(\Email\ParseErrorCode::InvalidDisplayNamePhrase, $result->invalidReasonCode);
    }

    public function testDisplayNamePhraseValidationAllowsQuotedNames(): void
    {
        // A quoted-string display name is always phrase-valid — no restriction on contents.
        $opts = (new ParseOptions())->withValidateDisplayNamePhrase(true);
        $result = (new Parse(null, $opts))->parseSingle('"Jöhn Q. Public" <john@example.com>');
        $this->assertFalse($result->invalid);
    }

    /**
     * rfc5322() enforces dot-atom structure (§3.2.3) — leading, trailing, and
     * consecutive dots in the local part are rejected, matching the actual
     * obs-local-part ABNF (§4.4: `word *("." word)`, words non-empty). The
     * maximally permissive dot placement lives in rfc2822()/withAllowObsLocalPart.
     */
    public function testRfc5322RejectsEdgeAndConsecutiveDotsWithLenientEscapeHatch(): void
    {
        $tight = new Parse(null, ParseOptions::rfc5322());
        $lenient = new Parse(null, ParseOptions::rfc2822());
        $optIn = new Parse(null, ParseOptions::rfc5322()->withAllowObsLocalPart(true));

        foreach (['.a@example.com', 'a.@example.com', 'a..b@example.com'] as $addr) {
            $this->assertTrue($tight->parseSingle($addr)->invalid, "rfc5322 should reject {$addr}");
            $this->assertFalse($lenient->parseSingle($addr)->invalid, "rfc2822 should accept {$addr}");
            $this->assertFalse($optIn->parseSingle($addr)->invalid, "obs opt-in should accept {$addr}");
        }
        // A well-formed dotted local part stays valid in the tight preset.
        $this->assertFalse($tight->parseSingle('a.b.c@example.com')->invalid);
    }

    /**
     * `""@domain` is a syntactically-empty quoted local-part (RFC 5321 §4.1.2).
     * rejectEmptyQuotedLocalPart controls whether it is accepted; the default
     * (false) accepts it. Guards the state-machine fix that recognises an empty
     * quote as quoted (quote_temp is empty, so content-emptiness can't signal it).
     */
    public function testEmptyQuotedLocalPartAcceptanceIsConfigurable(): void
    {
        $accept = new Parse(null, ParseOptions::rfc5322()->withRejectEmptyQuotedLocalPart(false));
        $reject = new Parse(null, ParseOptions::rfc5322()->withRejectEmptyQuotedLocalPart(true));

        $ok = $accept->parseSingle('""@example.com');
        $this->assertFalse($ok->invalid);
        $this->assertSame('""@example.com', $ok->address);

        $bad = $reject->parseSingle('""@example.com');
        $this->assertTrue($bad->invalid);
        $this->assertSame(\Email\ParseErrorCode::EmptyQuotedLocalPart, $bad->invalidReasonCode);

        // A display-name quote must not leak the quoted flag onto the real local-part.
        $named = $accept->parseSingle('"John Doe" <j@example.com>');
        $this->assertFalse($named->invalid);
        $this->assertSame('j', $named->localPart);
    }

    /**
     * The RFC 5321 §4.5.3.1 octet limits can be turned off wholesale via
     * enforceLengthLimits(false) — or raised via withLengthLimits() — for callers
     * on systems that permit longer local parts than the 64-octet default.
     */
    public function testLengthLimitsCanBeDisabled(): void
    {
        $long = str_repeat('a', 65).'@example.com';
        $this->assertSame(
            \Email\ParseErrorCode::LocalPartTooLong,
            (new Parse(null, ParseOptions::rfc5322()))->parseSingle($long)->invalidReasonCode,
        );
        $this->assertFalse(
            (new Parse(null, ParseOptions::rfc5322()->withEnforceLengthLimits(false)))->parseSingle($long)->invalid,
        );
    }

    /**
     * Structural over-acceptance fixes surfaced by gold-standard differential
     * testing (dominicsayers/isemail corpus). Each input is malformed and must be
     * rejected; well-formed neighbours must stay valid.
     */
    public function testStructuralOverAcceptanceRejections(): void
    {
        $p = new Parse(null, ParseOptions::rfc5322());
        $Err = \Email\ParseErrorCode::class;

        // Unclosed domain literal (no closing ']').
        $this->assertSame($Err::UnterminatedSquareBracket, $p->parseSingle('test@[1.2.3.4')->invalidReasonCode);
        $this->assertFalse($p->parseSingle('test@[1.2.3.4]')->invalid);

        // Unbalanced nested comment ("((x)" is not closed by one ")").
        $this->assertSame($Err::UnterminatedComment, $p->parseSingle('((comment)test@iana.org')->invalidReasonCode);
        $this->assertFalse($p->parseSingle('(comment)test@iana.org')->invalid);      // leading CFWS ok
        $this->assertFalse($p->parseSingle('test@iana.org(comment)')->invalid);      // trailing CFWS ok
        $this->assertFalse($p->parseSingle('((a)(b))test@iana.org')->invalid);       // balanced nesting ok

        // A quoted-string is a whole word: atext or a second quote may not abut it.
        $this->assertSame($Err::AtextAfterQuotedString, $p->parseSingle('"test"test@iana.org')->invalidReasonCode);
        $this->assertSame($Err::AtextAfterQuotedString, $p->parseSingle('"test""test"@iana.org')->invalidReasonCode);
        $this->assertFalse($p->parseSingle('"test".x@iana.org')->invalid);           // obs word.word ok
        $this->assertFalse($p->parseSingle('"test"@iana.org')->invalid);

        // Control character in the domain.
        $this->assertTrue($p->parseSingle("test@\x07.org")->invalid);
    }

    /**
     * Single-address parsing rejects CR/LF surrounding an address by default (a lone
     * addr-spec has no line endings); spaces/tabs are still trimmed. trimSingleAddress-
     * Whitespace opts back into liberal trimming, and allowedWhitespace restricts the
     * folding/separator set (e.g. allow LF but not a lone CR).
     */
    public function testWhitespacePolicy(): void
    {
        $strict = new Parse(null, ParseOptions::rfc5322());
        $this->assertTrue($strict->parseSingle("test@iana.org\r\n")->invalid);
        $this->assertTrue($strict->parseSingle("test@iana.org\r")->invalid);
        $this->assertFalse($strict->parseSingle('test@iana.org ')->invalid);   // trailing space trims
        $this->assertFalse($strict->parseSingle(" test@iana.org")->invalid);   // leading space trims

        // Opt into liberal single-address whitespace trimming.
        $lenient = new Parse(null, ParseOptions::rfc5322()->withTrimSingleAddressWhitespace(true));
        $this->assertFalse($lenient->parseSingle("test@iana.org\r\n")->invalid);

        // Multi-address: CR/LF act as separators regardless.
        $multi = (new Parse(null, ParseOptions::rfc5322()))->parseMultiple("a@b.com\r\nc@d.com");
        $this->assertCount(2, $multi->emailAddresses);
        $this->assertFalse($multi->emailAddresses[0]->invalid);
        $this->assertFalse($multi->emailAddresses[1]->invalid);

        // Restrict the allowed set: permit LF but reject a lone CR.
        $noCarriageReturn = new Parse(null, ParseOptions::rfc5322()->withAllowedWhitespace([' ', "\t", "\n"]));
        $this->assertTrue($noCarriageReturn->parseMultiple("a@b.com\rc@d.com")->emailAddresses[0]->invalid);
    }

    /**
     * Gold-standard conformance fixes (dominicsayers/isemail corpus): comment
     * quoted-pairs and control chars, atext-after-comment, control chars in quoted
     * strings, and dangling trailing folding whitespace in single-address mode.
     */
    public function testCorpusConformanceRejections(): void
    {
        $p = new Parse(null, ParseOptions::rfc5322());
        $Err = \Email\ParseErrorCode::class;

        // "\)" is a quoted-pair, so the comment is never closed.
        $this->assertSame($Err::UnterminatedComment, $p->parseSingle('(comment\\)test@iana.org')->invalidReasonCode);
        $this->assertFalse($p->parseSingle('(a\\)b)test@iana.org')->invalid);   // escaped paren then real close
        // Control chars in comments and quoted strings.
        $this->assertSame($Err::ControlCharInComment, $p->parseSingle("(\r)test@iana.org")->invalidReasonCode);
        $this->assertSame($Err::InvalidCharInQuotedString, $p->parseSingle("\"\rx\"@iana.org")->invalidReasonCode);
        // A comment may not split one unquoted local-part atom — rejected at '@'.
        $this->assertSame($Err::AtextAfterComment, $p->parseSingle('test(comment)test@iana.org')->invalidReasonCode);
        $this->assertSame($Err::AtextAfterComment, $p->parseSingle('<a(c)b@iana.org>')->invalidReasonCode);
        // A comment cannot hide a token abutting a quoted-string — atext ("x"(c)y) or a
        // second quoted-string ("x"(c)"y") is as invalid as without the comment; but
        // "x"(c).y (comment = trailing CFWS, dot separates) is fine.
        $this->assertSame($Err::AtextAfterComment, $p->parseSingle('"x"(c)y@iana.org')->invalidReasonCode);
        $this->assertSame($Err::AtextAfterComment, $p->parseSingle('"x"(c)"y"@iana.org')->invalidReasonCode);
        $this->assertFalse($p->parseSingle('"x"(c).y@iana.org')->invalid);
        // The same shape as a display-name phrase ("word CFWS word") stays valid.
        $this->assertFalse($p->parseSingle('"x"(c)"y" <a@b.com>')->invalid);
        $this->assertFalse($p->parseSingle('(comment)test@iana.org')->invalid);     // leading CFWS ok
        $this->assertFalse($p->parseSingle('test(comment)@iana.org')->invalid);     // comment at boundary ok
        // DEL (0x7f) is excluded from ctext/qtext, like the C0 controls.
        $this->assertSame($Err::ControlCharInComment, $p->parseSingle("(x\x7f)test@iana.org")->invalidReasonCode);
        $this->assertSame($Err::InvalidCharInQuotedString, $p->parseSingle("\"a\x7fb\"@iana.org")->invalidReasonCode);
        // Dangling trailing fold (space then CR/LF) in single mode.
        $this->assertTrue($p->parseSingle("test@iana.org \r\n")->invalid);
        $this->assertFalse($p->parseSingle('test@iana.org ')->invalid);             // plain trailing space ok
    }

    /**
     * A comment between two words of a display-name phrase is legal (RFC 5322
     * §3.2.5: "word CFWS word"). The atext-after-comment check must defer its
     * verdict to '@' vs '<' so it does not reject valid display names.
     */
    public function testCommentInDisplayNamePhraseIsValid(): void
    {
        $p = new Parse(null, ParseOptions::rfc5322());
        $this->assertFalse($p->parseSingle('John(comment)Doe <a@b.com>')->invalid);
        $this->assertFalse($p->parseSingle('John (comment) Doe <a@b.com>')->invalid);
        // But the same shape as a bare local part is still rejected.
        $this->assertTrue($p->parseSingle('John(comment)Doe@b.com')->invalid);
    }

    /**
     * The trailing root-label dot (RFC 5321 §2.3.5) is accepted by default; the
     * withRejectTrailingDot() option turns it into an error.
     */
    public function testRejectTrailingDotOption(): void
    {
        // RFC 5321 §4.1.2 Domain and RFC 5322 dot-atom have no root-label dot: the
        // RFC presets reject it from 4.0; opting out keeps the lenient strip.
        foreach ([ParseOptions::rfc5321(), ParseOptions::rfc5322(), ParseOptions::rfc6531()] as $opts) {
            $this->assertSame(
                \Email\ParseErrorCode::TrailingDotNotAllowed,
                (new Parse(null, $opts))->parseSingle('test@iana.org.')->invalidReasonCode,
            );
        }
        $lenient = (new Parse(null, ParseOptions::rfc5322()->withRejectTrailingDot(false)))->parseSingle('test@iana.org.');
        $this->assertFalse($lenient->invalid);
        $this->assertSame('iana.org', $lenient->domain);
        $this->assertFalse((new Parse(null, new ParseOptions()))->parseSingle('test@iana.org.')->invalid);
        $this->assertFalse((new Parse(null, ParseOptions::rfc2822()))->parseSingle('test@iana.org.')->invalid);
    }

    /**
     * detectConfusableDomain flags mixed-script/homograph domains via the intl
     * Spoofchecker (opt-in, security policy — the address stays valid). Legitimate
     * single-script international domains are not flagged.
     */
    public function testConfusableDomainDetection(): void
    {
        if (!class_exists('Spoofchecker')) {
            $this->markTestSkipped('intl Spoofchecker not available');
        }

        $off = new Parse(null, ParseOptions::rfc6531()->withRequireFqdn(false));
        $on = new Parse(null, ParseOptions::rfc6531()->withRequireFqdn(false)->withDetectConfusableDomain(true));

        // Cyrillic "а" (U+0430) spoofing Latin "a" in an otherwise-Latin domain.
        $homograph = "user@\u{0430}pple.com";
        $flagged = $on->parseSingle($homograph);
        $this->assertFalse($flagged->invalid, 'a confusable domain is still syntactically valid');
        $this->assertTrue($flagged->domainIsSuspicious);
        // The detection is opt-in — off by default.
        $this->assertFalse($off->parseSingle($homograph)->domainIsSuspicious);

        // Legitimate domains — ASCII and single-script international — are not flagged.
        $this->assertFalse($on->parseSingle('user@apple.com')->domainIsSuspicious);
        $this->assertFalse($on->parseSingle("user@\u{043F}\u{043E}\u{0447}\u{0442}\u{0430}.\u{0440}\u{0444}")->domainIsSuspicious); // почта.рф
        $this->assertFalse($on->parseSingle('user@münchen.de')->domainIsSuspicious);
        // IP-literal domains carry no confusability signal.
        $this->assertFalse($on->parseSingle('user@[192.0.2.1]')->domainIsSuspicious);
    }

    /**
     * Malformed input must not be O(n^2). The invalid → skip-ahead path once
     * re-interpolated the full input on every remaining character; a large run of
     * structural-error characters would take seconds. Guard both correctness (still
     * invalid, no crash) and a generous linear-time budget.
     */
    public function testMalformedInputIsLinearTime(): void
    {
        $p = new Parse(null, ParseOptions::rfc5322());
        foreach (['@', '.', '<', '"'] as $char) {
            $start = hrtime(true);
            $result = $p->parseSingle(str_repeat($char, 200000));
            $elapsedMs = (hrtime(true) - $start) / 1e6;
            $this->assertTrue($result->invalid, "repeat({$char}) should be invalid");
            // Linear is ~40ms here; the old O(n^2) took multiple seconds. 2s is a wide,
            // non-flaky margin that still fails a quadratic regression.
            $this->assertLessThan(2000, $elapsedMs, "repeat({$char}) took {$elapsedMs}ms — possible O(n^2) regression");
        }
    }

    /**
     * strictMultiWhitespace makes multi-address parsing reject obsolete internal
     * folding per-address, while whitespace still separates addresses.
     */
    public function testStrictMultiWhitespace(): void
    {
        // Loose (default): internal fold "local @domain" is absorbed → one valid address.
        $loose = (new Parse(null, ParseOptions::rfc5322()))->parseMultiple('local @domain.com');
        $this->assertCount(1, $loose->emailAddresses);
        $this->assertFalse($loose->emailAddresses[0]->invalid);

        // Strict: the internal fold is not absorbed → the address is rejected.
        $strict = (new Parse(null, ParseOptions::rfc5322()->withStrictMultiWhitespace(true)))->parseMultiple('local @domain.com');
        $this->assertFalse($strict->success);

        // Between-address separation is unaffected in both modes — including whitespace
        // flanking a separator ("a@b.com , c@d.com"), which must not fail the next address.
        foreach ([false, true] as $strictMulti) {
            $parser = new Parse(null, ParseOptions::rfc5322()->withStrictMultiWhitespace($strictMulti));
            foreach (['a@b.com c@d.com', 'a@b.com , c@d.com', 'a@b.com ,c@d.com', 'a@b.com, c@d.com'] as $input) {
                $result = $parser->parseMultiple($input);
                $this->assertCount(2, $result->emailAddresses, "{$input} (strict=".($strictMulti ? '1' : '0').')');
                $this->assertFalse($result->emailAddresses[0]->invalid, $input);
                $this->assertFalse($result->emailAddresses[1]->invalid, $input);
            }
        }
    }

    /**
     * A quoted-string may be any word of an obs-local-part, not just the first
     * (RFC 5322 §3.4.1: `word *("." word)`, `word = atom / quoted-string`). These
     * used to surface the internal `ParserConfusion` code.
     */
    public function testQuotedStringAsNonFirstWord(): void
    {
        $p = new Parse(null, ParseOptions::rfc5322());
        foreach (['"x"."y"@iana.org', 'x."y"@iana.org', '"x".y@iana.org', '"a b"."c"@iana.org', '"x"."y"."z"@iana.org'] as $addr) {
            $this->assertFalse($p->parseSingle($addr)->invalid, $addr);
        }
        // Abutment without a separating dot is still invalid.
        $this->assertSame(\Email\ParseErrorCode::AtextAfterQuotedString, $p->parseSingle('"x""y"@iana.org')->invalidReasonCode);
    }

    /**
     * A domain literal is the entire domain — `[` after domain characters (or a
     * second literal) is rejected with a specific reason, not the internal
     * `ParserConfusion` marker.
     */
    public function testDomainLiteralPositionRejectedCleanly(): void
    {
        $p = new Parse(null, ParseOptions::rfc5322());
        $this->assertFalse($p->parseSingle('user@[1.2.3.4]')->invalid);
        foreach (['user@a[1.2.3.4]', 'user@x[1.2.3.4]', 'user@[1.2.3.4][5.6.7.8]'] as $addr) {
            $r = $p->parseSingle($addr);
            $this->assertSame(\Email\ParseErrorCode::InvalidOpeningBracket, $r->invalidReasonCode, $addr);
            $this->assertNotSame(\Email\ParseErrorCode::ParserConfusion, $r->invalidReasonCode);
        }
    }

    /**
     * C1 controls (U+0080–U+009F, 2-byte UTF-8) in comment content are rejected
     * when rejectC1Controls is set (rfc6531), matching local-part/quoted-string.
     */
    public function testC1ControlInCommentHonorsOption(): void
    {
        $c1 = "(x\xc2\x85)test@iana.org"; // U+0085 NEL inside a comment
        $strict = new Parse(null, ParseOptions::rfc6531()->withRequireFqdn(false));
        $this->assertSame(\Email\ParseErrorCode::ControlCharInComment, $strict->parseSingle($c1)->invalidReasonCode);
        // rfc5322 leaves rejectC1Controls off, so it is not rejected on that account.
        $this->assertNotSame(\Email\ParseErrorCode::ControlCharInComment, (new Parse(null, ParseOptions::rfc5322()))->parseSingle($c1)->invalidReasonCode);
    }

    /**
     * An empty quoted local part must survive both `canonical()` (which must render
     * `""`, not drop it) and its use inside an angle-addr (`<""@host>` is a real empty
     * local part, not the "no local part" that starts an obs-route). Found by the
     * canonical-round-trip property test.
     */
    public function testEmptyQuotedLocalPartRoundTrips(): void
    {
        $p = new Parse(null, ParseOptions::rfc5322());

        $bare = $p->parseSingle('""@x.com');
        $this->assertFalse($bare->invalid);
        $this->assertSame('""@x.com', $bare->canonical());
        $this->assertFalse($p->parseSingle($bare->canonical())->invalid, 'canonical must re-parse');

        // Empty quoted local part inside angle brackets must not trigger obs-route.
        $this->assertFalse($p->parseSingle('<""@x.com>')->invalid);
        // A genuine obs-route (no local part) still works.
        $this->assertFalse($p->parseSingle('<@host.com:user@example.com>')->invalid);
    }

    public function testStrictIdnaAcceptsValidIdn(): void
    {
        // "bücher.de" is a well-formed IDNA label — valid under strict IDNA2008.
        $opts = ParseOptions::rfc6531()->withRequireFqdn(false);
        $result = (new Parse(null, $opts))->parseSingle('user@bücher.de');
        $this->assertFalse($result->invalid);
        $this->assertSame('xn--bcher-kva.de', $result->domainAscii);
    }

    public function testStrictIdnaRejectsBareLeadingHyphenLabel(): void
    {
        // Leading hyphen violates RFC 1035 §2.3.4 and IDNA2008 STD3 rules.
        // With strictIdna=true the idn_to_ascii() flags cause rejection.
        $opts = ParseOptions::rfc6531()->withRequireFqdn(false);
        $result = (new Parse(null, $opts))->parseSingle('user@-bücher.de');
        $this->assertTrue($result->invalid);
    }

    /**
     * The main-loop tokenizer walks the input with mb_substr($emails, $i, 1, $encoding),
     * so a non-UTF-8 caller encoding must be honored: the ISO-8859-1 byte 0xF6 ("ö") is
     * one character, not an invalid UTF-8 lead byte. Guards the encoding-threading path,
     * which the YAML spec harness (always UTF-8) never exercises.
     */
    public function testNonUtf8EncodingIsHonoredByTokenizer(): void
    {
        // "Jörg <j@example.com>" with ö as the single ISO-8859-1 byte 0xF6.
        $input = "J\xF6rg <j@example.com>";
        $result = (new Parse())->parseSingle($input, 'ISO-8859-1');

        $this->assertFalse($result->invalid);
        $this->assertSame('j', $result->localPart);
        $this->assertSame('example.com', $result->domain);
        // The 0xF6 byte is preserved verbatim as one character in the display name.
        $this->assertSame("J\xF6rg", $result->name);
    }

    /**
     * Latin-1 is single-byte, so it does not exercise mb_substr's variable-width
     * character indexing. Shift-JIS does: the kanji 日 is two bytes (0x93 0xFA) but
     * one character, and the tokenizer must advance by character, not by byte.
     */
    public function testVariableWidthEncodingIsHonoredByTokenizer(): void
    {
        $input = mb_convert_encoding('日本 <j@example.com>', 'SJIS', 'UTF-8');
        $result = (new Parse())->parseSingle($input, 'SJIS');

        $this->assertFalse($result->invalid);
        $this->assertSame('j', $result->localPart);
        $this->assertSame('example.com', $result->domain);
        // The two 2-byte kanji round-trip intact — proof the byte offsets never split a char.
        $this->assertSame('日本', mb_convert_encoding($result->name, 'UTF-8', 'SJIS'));
    }

    /**
     * Malformed UTF-8 in the local part (a lone 0x80 continuation byte). Whether the
     * mb_check_encoding guard ever sees the bad byte depends on mbstring: PHP 8.1/8.2
     * preserve it through mb_substr (so it is rejected as InvalidUtf8Encoding), while
     * 8.3+ substitute it during tokenization (so it never reaches the guard). Probe the
     * runtime behavior rather than the version, and require rejection only where the
     * tokenizer preserves invalid bytes; everywhere else the parser must still return a
     * deterministic, crash-free result.
     */
    public function testMalformedUtf8LocalPartHandling(): void
    {
        $loneByte = pack('C', 0x80); // a lone UTF-8 continuation byte
        $input = 'us'.$loneByte.'er@example.com';
        $result = (new Parse())->parseSingle($input);

        if (mb_substr($loneByte, 0, 1, 'UTF-8') === $loneByte) {
            $this->assertTrue($result->invalid);
            $this->assertSame(\Email\ParseErrorCode::InvalidUtf8Encoding, $result->invalidReasonCode);
        } else {
            // Byte sanitized before validation; result must be deterministic.
            $this->assertSame($result->invalid, (new Parse())->parseSingle($input)->invalid);
        }
    }

    /**
     * RFC 5321 §4.5.3.1 octet limits are exclusive upper bounds; verify each comparison
     * accepts the exact maximum and rejects one octet past it (guards `>` vs `>=`):
     *   - local part 64 (§4.5.3.1.1), domain label 63 (§4.5.3.1.2), whole address 254.
     */
    public function testLengthBoundariesAcceptMaxAndRejectOneOver(): void
    {
        $p = new Parse();
        $Err = \Email\ParseErrorCode::class;

        // Local part: 64 octets is the maximum; 65 is over.
        $this->assertFalse($p->parseSingle(str_repeat('a', 64).'@example.com')->invalid);
        $this->assertSame($Err::LocalPartTooLong, $p->parseSingle(str_repeat('a', 65).'@example.com')->invalidReasonCode);

        // Domain label: 63 octets is the maximum; 64 is over.
        $this->assertFalse($p->parseSingle('u@'.str_repeat('a', 63).'.com')->invalid);
        $this->assertSame($Err::DomainLabelTooLong, $p->parseSingle('u@'.str_repeat('a', 64).'.com')->invalidReasonCode);

        // Whole address: 254 octets is the maximum; 255 is over. Labels kept <= 63.
        $at254 = str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 61);
        $this->assertSame(254, strlen($at254));
        $this->assertFalse($p->parseSingle($at254)->invalid);
        $at255 = str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 62);
        $this->assertSame($Err::TotalLengthExceeded, $p->parseSingle($at255)->invalidReasonCode);
    }

    /**
     * When idn_to_ascii() cannot produce a valid A-label (here a U-label whose punycode
     * expansion overflows the 63-octet limit), normalizeDomainAscii() returns null and
     * the address is rejected with PunycodeConversionFailed rather than crashing.
     */
    public function testPunycodeConversionFailureIsReported(): void
    {
        $result = (new Parse())->parseSingle('user@'.str_repeat('ä', 70).'.de');
        $this->assertTrue($result->invalid);
        $this->assertSame(\Email\ParseErrorCode::PunycodeConversionFailed, $result->invalidReasonCode);
    }

    /**
     * IDN conversion assumes UTF-8. A non-ASCII domain supplied under a mismatched caller
     * encoding (Shift-JIS bytes reinterpreted by idn_to_ascii) must fail gracefully — a
     * clean invalid result, never an exception or warning.
     */
    public function testMismatchedEncodingDomainFailsGracefully(): void
    {
        $input = mb_convert_encoding('user@日本.com', 'SJIS', 'UTF-8');
        $result = (new Parse())->parseSingle($input, 'SJIS');
        $this->assertTrue($result->invalid);
        $this->assertNotNull($result->invalidReasonCode);
    }

    /**
     * With NFC normalization enabled (rfc6531), Normalizer::normalize() runs before the
     * mb_check_encoding guard and returns false on malformed UTF-8, so a preserved bad
     * byte surfaces as LocalPartCannotBeNormalized (RFC 6532 §3.1) rather than
     * InvalidUtf8Encoding. Gated on the same mbstring tokenizer behavior as
     * testMalformedUtf8LocalPartHandling: 8.3+ substitutes the byte before it is reached.
     */
    public function testLocalPartNormalizationFailureIsReported(): void
    {
        $parser = new Parse(null, ParseOptions::rfc6531()->withRequireFqdn(false));
        $this->assertSame(ParseErrorCode::InvalidUtf8Encoding, $parser->parseSingle("us\x80er@example.com")->invalidReasonCode);

        // Another declared encoding is not checked up front, so NFC meets the raw bytes.
        foreach (["us\xE9r@example.com", "\"us\xE9r\"@example.com"] as $input) {
            $this->assertSame(ParseErrorCode::LocalPartCannotBeNormalized, $parser->parseSingle($input, 'ISO-8859-1')->invalidReasonCode);
        }
    }

    /**
     * Exercises every `withX()` fluent builder. Each call must return a new
     * instance with the targeted field flipped and every other field preserved.
     */
    public function testAllFluentBuildersToggleTheTargetedField(): void
    {
        $base = new ParseOptions();
        $cases = [
            ['withAllowUtf8LocalPart',         false, 'allowUtf8LocalPart'],
            ['withAllowObsLocalPart',          true,  'allowObsLocalPart'],
            ['withAllowQuotedString',          false, 'allowQuotedString'],
            ['withValidateQuotedContent',      true,  'validateQuotedContent'],
            ['withRejectEmptyQuotedLocalPart', true,  'rejectEmptyQuotedLocalPart'],
            ['withAllowUtf8Domain',            false, 'allowUtf8Domain'],
            ['withAllowDomainLiteral',         false, 'allowDomainLiteral'],
            ['withRequireFqdn',                true,  'requireFqdn'],
            ['withValidateIpGlobalRange',      false, 'validateIpGlobalRange'],
            ['withRejectC0Controls',           true,  'rejectC0Controls'],
            ['withRejectC1Controls',           true,  'rejectC1Controls'],
            ['withApplyNfcNormalization',      true,  'applyNfcNormalization'],
            ['withEnforceLengthLimits',        false, 'enforceLengthLimits'],
            ['withIncludeDomainAscii',         true,  'includeDomainAscii'],
            ['withValidateDisplayNamePhrase',  true,  'validateDisplayNamePhrase'],
            ['withStrictIdna',                 true,  'strictIdna'],
            ['withAllowObsRoute',              true,  'allowObsRoute'],
            ['withTrimSingleAddressWhitespace', true, 'trimSingleAddressWhitespace'],
            ['withStrictMultiWhitespace',      true,  'strictMultiWhitespace'],
            ['withRejectTrailingDot',          true,  'rejectTrailingDot'],
            ['withDetectConfusableDomain',     true,  'detectConfusableDomain'],
            ['withAllowNameWithoutAngleAddr',  false, 'allowNameWithoutAngleAddr'],
            ['withAllowTextAfterAddress', true, 'allowTextAfterAddress'],
            ['withSeparatorEndsDomainLiteral', true,  'separatorEndsDomainLiteral'],
            ['withUseWhitespaceAsSeparator',   false, null],
        ];
        foreach ($cases as [$method, $value, $property]) {
            $new = $base->$method($value);
            $this->assertNotSame($base, $new, "{$method} must return a new instance");
            if ($property !== null) {
                $this->assertSame($value, $new->$property, "{$method} did not set {$property}");
            }
        }

        $withBanned = $base->withBannedChars(['%', '!']);
        $this->assertSame(['%' => true, '!' => true], $withBanned->getBannedChars());

        $withSeps = $base->withSeparators([';']);
        $this->assertSame([';' => true], $withSeps->getSeparators());

        $newLimits = new \Email\LengthLimits(32, 128, 32);
        $withLimits = $base->withLengthLimits($newLimits);
        $this->assertSame(32, $withLimits->getLengthLimits()->maxLocalPartLength);
    }

    /**
     * The state fields (bannedChars / separators / useWhitespaceAsSeparator /
     * lengthLimits) are `public readonly`, configured via the constructor or the
     * withX() builders. The deprecated mutating setters were removed in 4.0.
     */
    public function testStateFieldsArePublicReadonlyAndConfigurable(): void
    {
        $opts = (new ParseOptions())
            ->withBannedChars(['%'])
            ->withSeparators([';'])
            ->withUseWhitespaceAsSeparator(false)
            ->withLengthLimits(new \Email\LengthLimits(10, 20, 5));

        // Readable via the public readonly properties...
        $this->assertSame(['%' => true], $opts->bannedChars);
        $this->assertSame([';' => true], $opts->separators);
        $this->assertFalse($opts->useWhitespaceAsSeparator);
        $this->assertSame(10, $opts->lengthLimits->maxLocalPartLength);

        // ...and via the retained getters.
        $this->assertSame(['%' => true], $opts->getBannedChars());
        $this->assertSame([';' => true], $opts->getSeparators());
        $this->assertFalse($opts->getUseWhitespaceAsSeparator());
        $this->assertSame(10, $opts->getMaxLocalPartLength());
        $this->assertSame(20, $opts->getMaxTotalLength());
        $this->assertSame(5, $opts->getMaxDomainLabelLength());
    }

    /**
     * The mutators on the Parse class itself: setOptions() is deprecated but
     * still fluent (removed in 5.0); setLogger() implements PSR-3
     * LoggerAwareInterface (returns void).
     */
    public function testParseSetOptionsFluentAndSetLoggerIsLoggerAware(): void
    {
        $parser = new Parse();
        $this->assertInstanceOf(\Psr\Log\LoggerAwareInterface::class, $parser);

        $opts = ParseOptions::rfc5322();
        $this->assertSame($parser, $parser->setOptions($opts), 'setOptions() is fluent');
        $this->assertSame($opts, $parser->getOptions());

        // LoggerAwareInterface::setLogger() returns void; the injected logger is used.
        $parser->setLogger(new \Psr\Log\NullLogger());
        $this->assertFalse($parser->parseSingle('a@b.com')->invalid);
    }

    /**
     * Targeted error-code coverage for structural parse errors the main YAML
     * test harness doesn't exercise.
     */
    public function testStructuralParseErrorsCarryExpectedCode(): void
    {
        $cases = [
            ['<<a@x.com>',         \Email\ParseErrorCode::MultipleOpeningAngle],
            ['<local>',            \Email\ParseErrorCode::MissingDomainBeforeClosingAngle],
            ['a@[1.2.3.4]@y.com',  \Email\ParseErrorCode::StrayAtAfterDomain],
            ['[a@x.com',           \Email\ParseErrorCode::InvalidOpeningBracket],
            ['/foo@x.com',         \Email\ParseErrorCode::InvalidCharacterAtStart],
        ];

        foreach ($cases as [$input, $expected]) {
            $result = (new Parse())->parseSingle($input);
            $this->assertTrue($result->invalid, "{$input} should be invalid");
            $this->assertSame($expected, $result->invalidReasonCode, "{$input} wrong code");
        }
    }

    /**
     * RFC 5321 FQDN enforcement — exercises the FqdnRequired code path.
     */
    public function testRfc5321RequiresFqdn(): void
    {
        $opts = ParseOptions::rfc5321();
        $result = (new Parse(null, $opts))->parseSingle('user@localhost');
        $this->assertTrue($result->invalid);
        $this->assertSame(\Email\ParseErrorCode::FqdnRequired, $result->invalidReasonCode);
    }

    /**
     * Quoted-string content validation (RFC 5321 §4.1.2 qtextSMTP / quoted-pairSMTP).
     */
    /**
     * RFC 1035 §2.3.4 forbids domain labels starting or ending with a hyphen.
     * Validates Parse::validateDomainName() emits the precise error code at
     * both label positions — kills the mb_substr/mb_strlen mutants on that line.
     */
    public function testDomainLabelHyphenRejection(): void
    {
        $opts = ParseOptions::rfc5321()->withRequireFqdn(false);
        $parser = new Parse(null, $opts);

        $leading = $parser->parseSingle('user@-bad.example.com');
        $this->assertTrue($leading->invalid, 'leading hyphen label must be rejected');
        $this->assertSame(
            \Email\ParseErrorCode::DomainLabelStartsOrEndsWithHyphen,
            $leading->invalidReasonCode,
        );

        $trailing = $parser->parseSingle('user@bad-.example.com');
        $this->assertTrue($trailing->invalid, 'trailing hyphen label must be rejected');
        $this->assertSame(
            \Email\ParseErrorCode::DomainLabelStartsOrEndsWithHyphen,
            $trailing->invalidReasonCode,
        );

        // Mid-label hyphens are valid; passes the same check.
        $valid = $parser->parseSingle('user@my-domain.example.com');
        $this->assertFalse($valid->invalid);
    }

    /**
     * RFC 5321 §2.3.5 FQDN: reject single-label and trailing-empty-label domains.
     * Covers all three branches of the dotPos check at the FQDN gate.
     */
    public function testFqdnGateRejectsBadDotPositions(): void
    {
        $opts = ParseOptions::rfc5321();
        $parser = new Parse(null, $opts);

        // Single label (no dot at all) — dotPos === false branch
        $this->assertSame(
            \Email\ParseErrorCode::FqdnRequired,
            $parser->parseSingle('user@localhost')->invalidReasonCode,
        );

        // Bare TLD with trailing dot stripped → single label → FqdnRequired
        $this->assertSame(
            \Email\ParseErrorCode::FqdnRequired,
            (new Parse(null, $opts->withRejectTrailingDot(false)))->parseSingle('user@example.')->invalidReasonCode,
        );

        // Multi-label valid case
        $this->assertFalse($parser->parseSingle('user@example.com')->invalid);
    }

    /**
     * Length boundary tests — assert the exact cutoff (N accepted, N+1 rejected)
     * for the three RFC 5321 §4.5.3.1 limits. Kills IncrementInteger /
     * DecrementInteger / GreaterThan mutants on the length-comparison lines.
     */
    public function testLocalPartLengthBoundary(): void
    {
        $opts = new ParseOptions(lengthLimits: new \Email\LengthLimits(10, 254, 63));
        $parser = new Parse(null, $opts);

        // 10 octets: accepted; 11: rejected.
        $this->assertFalse($parser->parseSingle(str_repeat('a', 10).'@x.com')->invalid);
        $this->assertSame(
            \Email\ParseErrorCode::LocalPartTooLong,
            $parser->parseSingle(str_repeat('a', 11).'@x.com')->invalidReasonCode,
        );
    }

    public function testTotalLengthBoundary(): void
    {
        // maxTotalLength = 20, local + '@' + domain.
        $opts = new ParseOptions(lengthLimits: new \Email\LengthLimits(64, 20, 63));
        $parser = new Parse(null, $opts);

        // "abcdefgh@example.com" is exactly 20 octets — accepted at the boundary.
        $this->assertFalse($parser->parseSingle('abcdefgh@example.com')->invalid);
        // "abcdefghi@example.com" is 21 octets — over the limit.
        $this->assertSame(
            \Email\ParseErrorCode::TotalLengthExceeded,
            $parser->parseSingle('abcdefghi@example.com')->invalidReasonCode,
        );
    }

    public function testLegacyAsciiOnlyPatternAcceptsTrailingDot(): void
    {
        // Legacy/non-strict branch in validateLocalPart: allowObsLocalPart=false,
        // rejectC0Controls=false, allowUtf8LocalPart=false. The regex allows a
        // single trailing dot for v2.x backward compatibility.
        $opts = new ParseOptions();
        $opts = $opts->withAllowUtf8LocalPart(false);
        $parser = new Parse(null, $opts);

        $this->assertFalse($parser->parseSingle('user@example.com')->invalid);
        $this->assertFalse($parser->parseSingle('user.name@example.com')->invalid);
    }

    public function testC1ControlInQuotedStringRejectedUnderRfc6531(): void
    {
        // rfc6531() enables rejectC1Controls; a U+0080-U+009F character inside
        // a quoted-string must produce C1ControlInQuotedString.
        $opts = ParseOptions::rfc6531()->withRequireFqdn(false);
        // Construct a quoted local-part containing a C1 control (U+0080).
        $input = "\"a\u{0080}b\"@example.com";
        $r = (new Parse(null, $opts))->parseSingle($input);
        $this->assertTrue($r->invalid);
        $this->assertSame(
            \Email\ParseErrorCode::C1ControlInQuotedString,
            $r->invalidReasonCode,
        );
    }

    public function testMultipleInvalidAddressesReasonIsPlural(): void
    {
        // When a batch contains two or more invalid addresses, the top-level
        // $reason becomes "Invalid email addresses" (plural) — the second-error
        // branch on line ~844 of Parse.php flips $reason from the singular form.
        $result = (new Parse())->parseMultiple('first-bad@, second-bad@');
        $this->assertFalse($result->success);
        $this->assertSame('Invalid email addresses', $result->reason);
    }

    public function testQuotedLocalPartLengthIncludesWireDquotes(): void
    {
        // Quoted local-parts count the enclosing DQUOTEs in the wire-form length.
        // maxLocalPartLength = 5: `"abc"` (3 chars + 2 DQUOTE = 5 octets) is valid;
        // `"abcd"` (4 chars + 2 DQUOTE = 6 octets) is rejected.
        $opts = new ParseOptions(lengthLimits: new \Email\LengthLimits(5, 254, 63));
        $parser = new Parse(null, $opts);

        $this->assertFalse($parser->parseSingle('"abc"@x.com')->invalid);
        $this->assertSame(
            \Email\ParseErrorCode::LocalPartTooLong,
            $parser->parseSingle('"abcd"@x.com')->invalidReasonCode,
        );
    }

    /**
     * RFC 1035 §2.3.4 character set: domain labels are LDH (letters, digits, hyphen).
     * A label containing other characters is rejected as DomainContainsInvalidChars.
     */
    public function testDomainLabelInvalidCharactersRejected(): void
    {
        $opts = ParseOptions::rfc5321()->withRequireFqdn(false);
        $parser = new Parse(null, $opts);

        // Empty label (leading dot in domain) → empty string fails LDH regex
        $r = $parser->parseSingle('user@.example.com');
        $this->assertTrue($r->invalid);
        $this->assertSame(\Email\ParseErrorCode::DomainContainsInvalidChars, $r->invalidReasonCode);
    }

    public function testQuotedStringContentValidation(): void
    {
        $opts = (new ParseOptions())
            ->withValidateQuotedContent(true)
            ->withAllowUtf8LocalPart(false);
        $parser = new Parse(null, $opts);

        // Invalid escape: backslash followed by byte outside %d32-126 (SOH = 0x01).
        $r = $parser->parseSingle("\"a\\\x01b\"@example.com");
        $this->assertTrue($r->invalid);
        $this->assertSame(\Email\ParseErrorCode::InvalidEscapedCharInQuotedString, $r->invalidReasonCode);

        // Invalid escape — backslash followed by DEL (0x7F, one past the upper bound).
        // Exercises the `> 126` half of the quoted-pairSMTP check.
        $r = $parser->parseSingle("\"a\\\x7fb\"@example.com");
        $this->assertTrue($r->invalid);
        $this->assertSame(\Email\ParseErrorCode::InvalidEscapedCharInQuotedString, $r->invalidReasonCode);

        // Boundary: backslash followed by SPACE (0x20, the lower bound) — valid.
        $r = $parser->parseSingle("\"a\\ b\"@example.com");
        $this->assertFalse($r->invalid, 'backslash + SPACE (0x20) is a valid quoted-pair');

        // Boundary: backslash followed by ~ (0x7E, the upper bound) — valid.
        $r = $parser->parseSingle("\"a\\~b\"@example.com");
        $this->assertFalse($r->invalid, 'backslash + ~ (0x7E) is a valid quoted-pair');

        // Bare control byte inside the quoted string (no escape).
        $r = $parser->parseSingle("\"a\x01b\"@example.com");
        $this->assertTrue($r->invalid);
        $this->assertSame(\Email\ParseErrorCode::InvalidCharInQuotedString, $r->invalidReasonCode);

        // Boundary: byte 0x1F (US, the last C0 control) — rejected via `<= 31`.
        $r = $parser->parseSingle("\"a\x1fb\"@example.com");
        $this->assertTrue($r->invalid);
        $this->assertSame(\Email\ParseErrorCode::InvalidCharInQuotedString, $r->invalidReasonCode);

        // Boundary: byte 0x7F (DEL, the first DEL+ byte) — rejected via `>= 127`.
        $r = $parser->parseSingle("\"a\x7fb\"@example.com");
        $this->assertTrue($r->invalid);
        $this->assertSame(\Email\ParseErrorCode::InvalidCharInQuotedString, $r->invalidReasonCode);

        // Boundary: byte 0x20 (SPACE) is valid qtextSMTP — `<= 31` must not fire.
        $r = $parser->parseSingle('"a b"@example.com');
        $this->assertFalse($r->invalid);

        // Boundary: byte 0x7E (~) is valid qtextSMTP — `>= 127` must not fire.
        $r = $parser->parseSingle('"a~b"@example.com');
        $this->assertFalse($r->invalid);

        // Note: ParseErrorCode::TrailingBackslashInQuotedString is defensive-only —
        // the STATE_QUOTE backslash-counting logic always closes the quote before an
        // unescaped lone backslash can end up in `local_part_parsed`. Kept as a
        // safety net should the quote-closing logic change.
    }

    public function testValidAddressHasNullInvalidSeverity(): void
    {
        $result = (new Parse())->parseSingle('user@example.com');
        $this->assertFalse($result->invalid);
        $this->assertNull($result->invalidSeverity());
    }

    public function testStructuralFailureIsCriticalSeverity(): void
    {
        // Missing '@' — structural failure, unparseable.
        $result = (new Parse())->parseSingle('not-an-email');
        $this->assertTrue($result->invalid);
        $this->assertSame(\Email\ValidationSeverity::Critical, $result->invalidSeverity());
    }

    public function testPolicyFailureIsWarningSeverity(): void
    {
        // FQDN requirement: single-label domain is syntactically fine but policy-rejected.
        $opts = ParseOptions::rfc5321();
        $result = (new Parse(null, $opts))->parseSingle('user@localhost');
        $this->assertTrue($result->invalid);
        $this->assertSame(\Email\ValidationSeverity::Warning, $result->invalidSeverity());

        // Private-range IP literal is syntactically valid but rejected by the global-range rule.
        $result = (new Parse())->parseSingle('user@[192.168.0.1]');
        $this->assertTrue($result->invalid);
        $this->assertSame(\Email\ValidationSeverity::Warning, $result->invalidSeverity());
    }

    /**
     * Each factory preset is a fixed combination of 15 rule properties. Mutations
     * that flip any single boolean must be detected — this test asserts the exact
     * setting for every property in every preset, killing ~60 boolean-flip mutants
     * in ParseOptions in one pass.
     *
     * Source-of-truth table; if a preset's intent changes, update this table and
     * the matching factory method together.
     */
    public function testFactoryPresetsHaveExpectedRuleValues(): void
    {
        $presets = [
            'rfc5321' => [ParseOptions::rfc5321(), [
                'allowUtf8LocalPart' => false,
                'allowObsLocalPart' => false,
                'allowQuotedString' => true,
                'validateQuotedContent' => true,
                'rejectEmptyQuotedLocalPart' => true,
                'allowUtf8Domain' => false,
                'allowDomainLiteral' => true,
                'requireFqdn' => true,
                'validateIpGlobalRange' => true,
                'rejectC0Controls' => true,
                'rejectC1Controls' => false,
                'applyNfcNormalization' => false,
                'enforceLengthLimits' => true,
                'includeDomainAscii' => false,
                'validateDisplayNamePhrase' => false,
                'strictIdna' => false,
                'allowNameWithoutAngleAddr' => false,
                'separatorEndsDomainLiteral' => false,
                'allowObsRoute' => false,
                'allowTextAfterAddress' => false,
                'lineBreakReplacement' => null,
            ]],
            'rfc6531' => [ParseOptions::rfc6531(), [
                'allowUtf8LocalPart' => true,
                'allowObsLocalPart' => false,
                'allowQuotedString' => true,
                'validateQuotedContent' => true,
                'rejectEmptyQuotedLocalPart' => true,
                'allowUtf8Domain' => true,
                'allowDomainLiteral' => true,
                'requireFqdn' => true,
                'validateIpGlobalRange' => true,
                'rejectC0Controls' => true,
                'rejectC1Controls' => true,
                'applyNfcNormalization' => true,
                'enforceLengthLimits' => true,
                'includeDomainAscii' => true,
                'validateDisplayNamePhrase' => false,
                'strictIdna' => true,
                'allowNameWithoutAngleAddr' => false,
                'separatorEndsDomainLiteral' => false,
                'allowObsRoute' => false,
                'allowTextAfterAddress' => false,
                'lineBreakReplacement' => null,
            ]],
            'rfc5322' => [ParseOptions::rfc5322(), [
                'allowUtf8LocalPart' => false,
                'allowObsLocalPart' => false,
                'allowQuotedString' => true,
                'validateQuotedContent' => false,
                'rejectEmptyQuotedLocalPart' => false,
                'allowUtf8Domain' => false,
                'allowDomainLiteral' => true,
                'requireFqdn' => false,
                'validateIpGlobalRange' => true,
                'rejectC0Controls' => true,
                'rejectC1Controls' => false,
                'applyNfcNormalization' => false,
                'enforceLengthLimits' => true,
                'includeDomainAscii' => false,
                'validateDisplayNamePhrase' => false,
                'strictIdna' => false,
                'allowNameWithoutAngleAddr' => false,
                'separatorEndsDomainLiteral' => false,
                'allowObsRoute' => true,
                'allowTextAfterAddress' => false,
                'lineBreakReplacement' => null,
            ]],
            'rfc2822' => [ParseOptions::rfc2822(), [
                'allowUtf8LocalPart' => false,
                'allowObsLocalPart' => true,
                'allowQuotedString' => true,
                'validateQuotedContent' => false,
                'rejectEmptyQuotedLocalPart' => false,
                'allowUtf8Domain' => false,
                'allowDomainLiteral' => true,
                'requireFqdn' => false,
                'validateIpGlobalRange' => true,
                'rejectC0Controls' => false,
                'rejectC1Controls' => false,
                'applyNfcNormalization' => false,
                'enforceLengthLimits' => true,
                'includeDomainAscii' => false,
                'validateDisplayNamePhrase' => false,
                'strictIdna' => false,
                'allowNameWithoutAngleAddr' => true,
                'separatorEndsDomainLiteral' => false,
                'allowObsRoute' => true,
                'allowTextAfterAddress' => false,
                'lineBreakReplacement' => null,
            ]],
        ];

        foreach ($presets as $name => [$opts, $expected]) {
            foreach ($expected as $prop => $value) {
                $this->assertSame(
                    $value,
                    $opts->$prop,
                    "{$name}() {$prop} should be " . ($value ? 'true' : 'false'),
                );
            }
        }
    }

    public function testLengthLimitsDefaultsMatchRfc(): void
    {
        // RFC 5321 §4.5.3.1: 64-octet local-part, RFC 3696 EID 1690: 254-octet
        // total, RFC 1035 §2.3.4: 63-octet domain label. Assert the exact values
        // so mutations to the constructor defaults or preset factories are caught.
        $d = \Email\LengthLimits::createDefault();
        $this->assertSame(64, $d->maxLocalPartLength);
        $this->assertSame(254, $d->maxTotalLength);
        $this->assertSame(63, $d->maxDomainLabelLength);

        $r = \Email\LengthLimits::createRelaxed();
        $this->assertSame(128, $r->maxLocalPartLength);
        $this->assertSame(512, $r->maxTotalLength);
        $this->assertSame(128, $r->maxDomainLabelLength);

        // Default constructor without args matches createDefault().
        $empty = new \Email\LengthLimits();
        $this->assertSame(64, $empty->maxLocalPartLength);
        $this->assertSame(254, $empty->maxTotalLength);
        $this->assertSame(63, $empty->maxDomainLabelLength);
    }

    public function testEveryErrorCodeHasASeverity(): void
    {
        // Explicit mapping assertion — codes classified as Warning are structural
        // violations that callers may reasonably accept in non-SMTP contexts;
        // everything else is Critical. Adding a new ParseErrorCode without updating
        // this mapping should fail the last assertion below.
        $warning = [
            \Email\ParseErrorCode::Utf8NotAllowedInLocalPart,
            \Email\ParseErrorCode::Utf8NotAllowedInDomain,
            \Email\ParseErrorCode::QuotedStringNotAllowed,
            \Email\ParseErrorCode::ObsLocalPartNotAllowed,
            \Email\ParseErrorCode::NameWithoutAngleAddr,
            \Email\ParseErrorCode::DomainLiteralNotAllowed,
            \Email\ParseErrorCode::C0ControlInLocalPart,
            \Email\ParseErrorCode::C1ControlInLocalPart,
            \Email\ParseErrorCode::C1ControlInQuotedString,
            \Email\ParseErrorCode::EmptyQuotedLocalPart,
            \Email\ParseErrorCode::FqdnRequired,
            \Email\ParseErrorCode::IpNotInGlobalRange,
            \Email\ParseErrorCode::Ipv6NotInGlobalRange,
            \Email\ParseErrorCode::LocalPartTooLong,
            \Email\ParseErrorCode::TotalLengthExceeded,
            \Email\ParseErrorCode::DomainTooLong,
            \Email\ParseErrorCode::DomainLabelTooLong,
            \Email\ParseErrorCode::PunycodeConversionFailed,
        ];

        foreach (\Email\ParseErrorCode::cases() as $code) {
            $expected = in_array($code, $warning, true)
                ? \Email\ValidationSeverity::Warning
                : \Email\ValidationSeverity::Critical;
            $this->assertSame(
                $expected,
                $code->severity(),
                "{$code->name} should be {$expected->value}",
            );
        }

        // Every Warning entry must be a real case (catches typos in the list above).
        $this->assertCount(18, $warning);
    }

    public function testParseStreamYieldsTypedObjects(): void
    {
        $parser = new Parse();
        $gen = $parser->parseStream(['a@a.com', 'b@b.com']);
        $this->assertInstanceOf(\Generator::class, $gen);
        $results = iterator_to_array($gen, false);
        $this->assertCount(2, $results);
        $this->assertInstanceOf(\Email\ParsedEmailAddress::class, $results[0]);
        $this->assertSame('a', $results[0]->localPart);
        $this->assertSame('b.com', $results[1]->domain);
    }

    public function testParseStreamSplitsMultiAddressItems(): void
    {
        // Each input item may itself contain several comma-separated addresses;
        // parseStream yields one ParsedEmailAddress per address regardless.
        $parser = new Parse();
        $results = iterator_to_array(
            $parser->parseStream(['a@a.com, b@b.com', 'c@c.com']),
            false,
        );
        $this->assertCount(3, $results);
        $this->assertSame(['a', 'b', 'c'], array_map(fn ($r) => $r->localPart, $results));
    }

    public function testParseStreamAcceptsGeneratorInput(): void
    {
        // A caller-supplied generator should be consumed lazily.
        $input = (function () {
            yield 'one@example.com';
            yield 'two@example.com';
        })();

        $results = iterator_to_array((new Parse())->parseStream($input), false);
        $this->assertCount(2, $results);
        $this->assertSame('one', $results[0]->localPart);
        $this->assertSame('two', $results[1]->localPart);
    }

    public function testParseStreamEmitsInvalidEntries(): void
    {
        // Invalid addresses still appear in the stream — callers filter by $addr->invalid.
        $results = iterator_to_array(
            (new Parse())->parseStream(['valid@ok.com', 'not-an-email']),
            false,
        );
        $this->assertCount(2, $results);
        $this->assertFalse($results[0]->invalid);
        $this->assertTrue($results[1]->invalid);
    }

    public function testObsRouteIsAcceptedAndCapturedInRfc5322(): void
    {
        // RFC 5322 §4.4: obs-route prefix is recognized, captured, and discarded;
        // the real addr-spec (after the colon) becomes the parsed address.
        $result = (new Parse(null, ParseOptions::rfc5322()))
            ->parseSingle('<@hostA:user@hostB>');
        $this->assertFalse($result->invalid);
        $this->assertSame('user', $result->localPart);
        $this->assertSame('hostB', $result->domain);
        $this->assertSame('@hostA', $result->obsRoute);
    }

    public function testObsRouteSupportsMultipleHosts(): void
    {
        // Multiple routed hosts joined by comma per obs-domain-list.
        $result = (new Parse(null, ParseOptions::rfc5322()))
            ->parseSingle('<@hostA,@hostB:user@hostC>');
        $this->assertFalse($result->invalid);
        $this->assertSame('user', $result->localPart);
        $this->assertSame('hostC', $result->domain);
        $this->assertSame('@hostA,@hostB', $result->obsRoute);
    }

    public function testObsRoutePreservesDisplayName(): void
    {
        $result = (new Parse(null, ParseOptions::rfc5322()))
            ->parseSingle('John Doe <@route.com:jdoe@example.com>');
        $this->assertFalse($result->invalid);
        $this->assertSame('John Doe', $result->nameParsed);
        $this->assertSame('jdoe', $result->localPart);
        $this->assertSame('example.com', $result->domain);
        $this->assertSame('@route.com', $result->obsRoute);
    }

    public function testObsRouteInMultiAddressBatch(): void
    {
        // Each address in a batch parses its own obs-route independently.
        $result = (new Parse(null, ParseOptions::rfc5322()))
            ->parseMultiple('<@routeA:a@x.com>, <@routeB:b@y.com>');
        $this->assertTrue($result->success);
        $this->assertCount(2, $result->emailAddresses);
        $this->assertSame('@routeA', $result->emailAddresses[0]->obsRoute);
        $this->assertSame('@routeB', $result->emailAddresses[1]->obsRoute);
    }

    public function testObsRouteRejectedWhenFlagIsOff(): void
    {
        // Default constructor (legacy mode) has allowObsRoute=false — the colon
        // inside <...> is rejected as an invalid domain character.
        $result = (new Parse(null, new ParseOptions()))
            ->parseSingle('<@hostA:user@hostB>');
        $this->assertTrue($result->invalid);
        $this->assertNull($result->obsRoute);

        // rfc5321() also keeps obs-route off per SMTP Mailbox strictness.
        $result = (new Parse(null, ParseOptions::rfc5321()))
            ->parseSingle('<@hostA:user@hostB>');
        $this->assertTrue($result->invalid);
    }

    public function testObsRouteIncompleteWithoutColonIsInvalid(): void
    {
        // `<@host>` has no colon — incomplete obs-route.
        $result = (new Parse(null, ParseOptions::rfc5322()))
            ->parseSingle('<@host>');
        $this->assertTrue($result->invalid);
        $this->assertSame(\Email\ParseErrorCode::IncompleteAddress, $result->invalidReasonCode);
    }

    public function testObsRouteWithEmptyAddrSpecIsInvalid(): void
    {
        // `<@hostA:>` — empty addr-spec after the colon.
        $result = (new Parse(null, ParseOptions::rfc5322()))
            ->parseSingle('<@hostA:>');
        $this->assertTrue($result->invalid);
    }

    public function testValidAddressHasNullObsRoute(): void
    {
        // A normal address produces obsRoute=null (not empty string).
        $result = (new Parse())->parseSingle('user@example.com');
        $this->assertNull($result->obsRoute);
    }

    /**
     * RFC 5322 §3.2.2 CFWS — folding whitespace is allowed around dot-atom
     * boundaries. Each case below is a structurally valid RFC 5322 addr-spec
     * that the v3.1 parser rejected as "Email address contains whitespace";
     * v3.2 absorbs the CFWS positionally via look-ahead in the WSP handler.
     */
    public function testCfwsTrailingLocalPart(): void
    {
        // "local @domain" — trailing CFWS on local-part dot-atom.
        $result = (new Parse())->parseSingle('local @domain.com');
        $this->assertFalse($result->invalid);
        $this->assertSame('local', $result->localPart);
        $this->assertSame('domain.com', $result->domain);
    }

    public function testCfwsLeadingDomain(): void
    {
        // "local@ domain" — leading CFWS on domain dot-atom.
        $result = (new Parse())->parseSingle('local@ domain.com');
        $this->assertFalse($result->invalid);
        $this->assertSame('local', $result->localPart);
        $this->assertSame('domain.com', $result->domain);
    }

    public function testCfwsAroundAtSymbol(): void
    {
        $result = (new Parse())->parseSingle('local @ domain.com');
        $this->assertFalse($result->invalid);
        $this->assertSame('local', $result->localPart);
        $this->assertSame('domain.com', $result->domain);
    }

    public function testCfwsInsideAngleAddr(): void
    {
        // Whitespace inside <> flanking the addr-spec.
        $result = (new Parse())->parseSingle('John Doe <  local@domain.com  >');
        $this->assertFalse($result->invalid);
        $this->assertSame('John Doe', $result->nameParsed);
        $this->assertSame('local', $result->localPart);
        $this->assertSame('domain.com', $result->domain);
    }

    public function testCfwsAroundAtInsideAngleAddr(): void
    {
        $result = (new Parse())->parseSingle('<local @ domain.com>');
        $this->assertFalse($result->invalid);
        $this->assertSame('local', $result->localPart);
        $this->assertSame('domain.com', $result->domain);
    }

    public function testCfwsFoldingWhitespace(): void
    {
        // Folded whitespace (LF + WSP) is absorbed by the CFWS lookahead. Single-address
        // parsing rejects CR/LF by default (a lone addr-spec has no line endings), so
        // enable liberal whitespace trimming to accept obsolete internal folding.
        $opts = (new ParseOptions())->withTrimSingleAddressWhitespace(true);
        $result = (new Parse(null, $opts))->parseSingle("local\n\t@domain.com");
        $this->assertFalse($result->invalid);
        $this->assertSame('local', $result->localPart);
        $this->assertSame('domain.com', $result->domain);
    }

    public function testToArrayRoundTripsLegacyShape(): void
    {
        // Parse an address both ways; toArray() on the typed object must match
        // the legacy parse() output exactly (same keys, same order, same types).
        $parser = new Parse();
        $legacy = $parser->parse('"J Doe" <john@example.com> (nickname)', false);
        $typed = $parser->parseSingle('"J Doe" <john@example.com> (nickname)');

        $this->assertSame($legacy, $typed->toArray());
    }

    public function testToArrayPreservesErrorCode(): void
    {
        $typed = (new Parse())->parseSingle('not-an-email');
        $arr = $typed->toArray();
        $this->assertTrue($arr['invalid']);
        $this->assertInstanceOf(\Email\ParseErrorCode::class, $arr['invalid_reason_code']);
    }

    public function testToJsonProducesParseableJson(): void
    {
        $typed = (new Parse())->parseSingle('user@example.com');
        $decoded = json_decode($typed->toJson(), true);
        $this->assertIsArray($decoded);
        $this->assertSame('user', $decoded['local_part']);
        $this->assertSame('example.com', $decoded['domain']);
    }

    public function testToJsonSerializesErrorCodeAsString(): void
    {
        // ParseErrorCode is a BackedEnum; json_encode emits its backing value.
        $typed = (new Parse())->parseSingle('<<a@b.com>');
        $decoded = json_decode($typed->toJson(), true);
        $this->assertSame('multiple_opening_angle', $decoded['invalid_reason_code']);
    }

    public function testToJsonEmitsUnescapedUnicode(): void
    {
        // Asserts JSON_UNESCAPED_UNICODE is in the flag set — without it, "münchen"
        // would become "m\u00fcnchen". Catches bitwise-or regressions in toJson().
        $typed = (new Parse())->parseSingle('user@münchen.de');
        $this->assertStringContainsString('münchen', $typed->toJson());
        $this->assertStringNotContainsString('\u00', $typed->toJson());
    }

    public function testToJsonPassesCallerFlagsThrough(): void
    {
        // Caller-supplied flags must reach json_encode (bitwise-or, not &).
        $typed = (new Parse())->parseSingle('user@example.com');
        $pretty = $typed->toJson(JSON_PRETTY_PRINT);
        $this->assertStringContainsString("\n", $pretty);
    }

    public function testStringableReturnsSimpleAddressWhenValid(): void
    {
        $typed = (new Parse())->parseSingle('"J Doe" <john@example.com>');
        $this->assertSame('john@example.com', (string) $typed);
    }

    public function testStringableReturnsEmptyStringWhenInvalid(): void
    {
        $typed = (new Parse())->parseSingle('not-an-email');
        $this->assertSame('', (string) $typed);
    }

    public function testCanonicalAddrSpecWithoutName(): void
    {
        $typed = (new Parse())->parseSingle('john@example.com');
        $this->assertSame('john@example.com', $typed->canonical());
    }

    public function testCanonicalAddrSpecWithSimpleName(): void
    {
        // Atext-only name needs no quotes.
        $typed = (new Parse())->parseSingle('John Doe <john@example.com>');
        $this->assertSame('John Doe <john@example.com>', $typed->canonical());
    }

    public function testCanonicalStripsUnnecessaryNameQuotes(): void
    {
        // Input had quotes; canonical form drops them because the name is
        // pure atext+WSP and quoting is not required per RFC 5322 §3.2.5.
        $typed = (new Parse())->parseSingle('"John Doe" <john@example.com>');
        $this->assertSame('John Doe <john@example.com>', $typed->canonical());
    }

    public function testCanonicalKeepsRequiredNameQuotes(): void
    {
        // Period in display name requires quoting (it's not atext).
        $typed = (new Parse())->parseSingle('"John Q. Public" <john@example.com>');
        $this->assertSame('"John Q. Public" <john@example.com>', $typed->canonical());
    }

    public function testCanonicalQuotesLocalPartWhenRequired(): void
    {
        // Local-part with a space must be quoted per RFC 5322 §3.2.4.
        $typed = (new Parse())->parseSingle('"with space"@example.com');
        $this->assertSame('"with space"@example.com', $typed->canonical());
    }

    public function testCanonicalReturnsEmptyForInvalidAddress(): void
    {
        $typed = (new Parse())->parseSingle('not-an-email');
        $this->assertSame('', $typed->canonical());
    }

    public function testParseResultToArrayRoundTripsLegacyShape(): void
    {
        $parser = new Parse();
        $legacy = $parser->parse('a@a.com, b@b.com', true);
        $typed = $parser->parseMultiple('a@a.com, b@b.com');

        $this->assertSame($legacy, $typed->toArray());
    }

    public function testParseResultToJsonProducesParseableJson(): void
    {
        $typed = (new Parse())->parseMultiple('a@a.com, b@b.com');
        $decoded = json_decode($typed->toJson(), true);
        $this->assertTrue($decoded['success']);
        $this->assertCount(2, $decoded['email_addresses']);
        $this->assertSame('a', $decoded['email_addresses'][0]['local_part']);
    }

    public function testParseResultToJsonEmitsUnescapedUnicode(): void
    {
        $typed = (new Parse())->parseMultiple('user@münchen.de');
        $this->assertStringContainsString('münchen', $typed->toJson());
        $this->assertStringNotContainsString('\u00', $typed->toJson());
    }

    public function testParseResultToJsonPassesCallerFlagsThrough(): void
    {
        $typed = (new Parse())->parseMultiple('a@a.com, b@b.com');
        $this->assertStringContainsString("\n", $typed->toJson(JSON_PRETTY_PRINT));
    }

    public function testLocalPartNormalizerRewritesLocalPart(): void
    {
        // Gmail-style: strip dots and +tags from the local-part for gmail.com.
        $gmailNormalizer = function (string $local, string $domain): string {
            if ($domain !== 'gmail.com') {
                return $local;
            }
            $local = str_replace('.', '', $local);
            $plus = strpos($local, '+');

            return $plus === false ? $local : substr($local, 0, $plus);
        };

        $opts = ParseOptions::rfc5322()->withLocalPartNormalizer($gmailNormalizer);
        $result = (new Parse(null, $opts))->parseSingle('john.doe+spam@gmail.com');

        $this->assertFalse($result->invalid);
        $this->assertSame('johndoe', $result->localPartParsed);
        $this->assertSame('johndoe@gmail.com', $result->simpleAddress);
        // original_address retains the verbatim input for audit.
        $this->assertSame('john.doe+spam@gmail.com', $result->originalAddress);
    }

    public function testLocalPartNormalizerSkipsOtherDomains(): void
    {
        // The normalizer is gmail-specific; other domains pass through.
        $normalizer = fn (string $local, string $domain) => $domain === 'gmail.com'
            ? str_replace('.', '', $local)
            : $local;

        $opts = ParseOptions::rfc5322()->withLocalPartNormalizer($normalizer);
        $result = (new Parse(null, $opts))->parseSingle('j.doe@example.com');

        $this->assertSame('j.doe', $result->localPartParsed);
    }

    public function testLocalPartNormalizerNotInvokedOnInvalidAddress(): void
    {
        // Invalid address short-circuits validateLocalPart; the normalizer
        // must not run on unvalidated input.
        $invocations = 0;
        $normalizer = function (string $local, string $domain) use (&$invocations): string {
            ++$invocations;

            return $local;
        };

        $opts = ParseOptions::rfc5322()->withLocalPartNormalizer($normalizer);
        (new Parse(null, $opts))->parseSingle('not-an-email');

        $this->assertSame(0, $invocations);
    }

    public function testLocalPartNormalizerCanBeClearedByPassingNull(): void
    {
        $normalizer = fn (string $l) => strtolower($l);
        $a = ParseOptions::rfc5322()->withLocalPartNormalizer($normalizer);
        $b = $a->withLocalPartNormalizer(null);

        $this->assertNotNull($a->localPartNormalizer);
        $this->assertNull($b->localPartNormalizer);
    }

    /**
     * Reentrancy: parse() keeps its state in a fresh per-call ParseContext, never
     * on the Parse instance, so a localPartNormalizer callback may re-enter the
     * SAME parser mid-parse without corrupting the outer parse. If any parse
     * state were stored on $this, the inner call would clobber the outer one.
     */
    public function testParserIsReentrantAcrossLocalPartNormalizer(): void
    {
        /** @var Parse|null $parser */
        $parser = null;
        $innerResult = null;
        /** @var bool $reentered */
        $reentered = false;

        // Runs while the outer parse is finalizing its address; re-enters the
        // same parser once. The flag is set BEFORE re-entering so the nested
        // call's own normalizer skips it (otherwise it recurses forever).
        $normalizer = function (string $localPart, string $domain) use (&$parser, &$reentered, &$innerResult): string {
            if (!$reentered) {
                $reentered = true;
                \assert($parser instanceof Parse);
                $innerResult = $parser->parseSingle('inner.user@nested.example.org');
            }

            return $localPart; // pass through unchanged
        };

        $parser = new Parse(null, (new ParseOptions())->withLocalPartNormalizer($normalizer));
        $outer = $parser->parseSingle('outer.name@outer.example.com');

        // Outer parse is intact despite the re-entrant inner parse.
        $this->assertFalse($outer->invalid);
        $this->assertSame('outer.name', $outer->localPart);
        $this->assertSame('outer.example.com', $outer->domain);

        // The inner (re-entrant) parse ran and returned its own correct result.
        $this->assertInstanceOf(\Email\ParsedEmailAddress::class, $innerResult, 'normalizer did not re-enter parse()');
        $this->assertFalse($innerResult->invalid);
        $this->assertSame('inner.user', $innerResult->localPart);
        $this->assertSame('nested.example.org', $innerResult->domain);
    }

    /**
     * The deprecated raw-array parse() must stay byte-identical to the typed
     * API's ->toArray(). The spec fixtures now drive the typed path, so this is
     * the oracle that guards the legacy array contract (until parse()'s 5.0
     * removal) and pins parse() == parseSingle()/parseMultiple()->toArray().
     */
    public function testDeprecatedParseEqualsTypedToArray(): void
    {
        $parser = new Parse(null, ParseOptions::rfc5322());

        // Single mode: valid, invalid, name-addr, IP-literal, comment.
        foreach ([
            '"J Doe" <john@example.com>',
            'not-an-email',
            'plain@example.com',
            'ip@[8.8.8.8]',
            'c@example.com (note)',
        ] as $in) {
            $this->assertSame(
                $parser->parse($in, false),
                $parser->parseSingle($in)->toArray(),
                "parse('{$in}', false) must equal parseSingle()->toArray()",
            );
        }

        // Multiple mode: a mixed batch (valid + invalid + name-addr).
        $batch = 'a@a.com, bad@, "Q" <q@example.com>';
        $this->assertSame(
            $parser->parse($batch, true),
            $parser->parseMultiple($batch)->toArray(),
            'parse(batch, true) must equal parseMultiple()->toArray()',
        );
    }

    /**
     * getInstance() is deprecated (removed in 5.0) but still a working public
     * method: it returns a shared Parse configured with default options.
     */
    public function testGetInstanceReturnsSharedDefaultInstance(): void
    {
        $a = Parse::getInstance();
        $b = Parse::getInstance();

        $this->assertInstanceOf(Parse::class, $a);
        $this->assertSame($a, $b, 'getInstance() must return the same shared instance');

        // Usable and applies the default (LEGACY) options.
        $this->assertFalse($a->parseSingle('john@example.com')->invalid);
    }

    /**
     * A quoted UTF-8 local part under an ASCII-only preset (rfc5321) is accepted
     * structurally by the parser, then rejected by the validation gate with the
     * precise code — exercises the allowUtf8LocalPart check in validateLocalPart().
     */
    public function testQuotedUtf8LocalPartRejectedUnderAsciiPreset(): void
    {
        $result = (new Parse(null, ParseOptions::rfc5321()))->parseSingle('"münchen"@example.com');

        $this->assertTrue($result->invalid);
        $this->assertSame(\Email\ParseErrorCode::Utf8NotAllowedInLocalPart, $result->invalidReasonCode);
    }

    /**
     * When the local-part normalizer rewrites a *quoted* local part, the display
     * form is re-derived with the quotes preserved — exercises the re-quote
     * branch after normalization.
     */
    public function testQuotedLocalPartIsRequotedAfterNormalizer(): void
    {
        $opts = ParseOptions::rfc5322()
            ->withLocalPartNormalizer(fn (string $local, string $domain): string => strtolower($local));
        $result = (new Parse(null, $opts))->parseSingle('"John Doe"@example.com');

        $this->assertFalse($result->invalid);
        $this->assertSame('john doe', $result->localPartParsed);
        // Quotes preserved because the local part still needs quoting.
        $this->assertSame('"john doe"', $result->localPart);
    }

    /**
     * A display name mixing a quoted word and unquoted atext — the quoted run is
     * flushed into the parsed name and parsing continues (exercises the NAME
     * sub-state quote-flush branch).
     */
    public function testDisplayNameMixesQuotedAndUnquotedWords(): void
    {
        $result = (new Parse(null, ParseOptions::rfc5322()))->parseSingle('"J" Doe <j@example.com>');

        $this->assertFalse($result->invalid);
        $this->assertSame('J Doe', $result->nameParsed);
        $this->assertSame('j@example.com', $result->simpleAddress);
    }

    /**
     * IP-literal domains are validated against the global range when
     * validateIpGlobalRange is on (rfc5321): private/reserved IPv4 and IPv6
     * literals are rejected, a globally-routable one is accepted.
     */
    public function testIpLiteralGlobalRangeValidation(): void
    {
        $parser = new Parse(null, ParseOptions::rfc5321());

        $this->assertSame(
            \Email\ParseErrorCode::IpNotInGlobalRange,
            $parser->parseSingle('user@[192.168.1.1]')->invalidReasonCode,
        );
        $this->assertSame(
            \Email\ParseErrorCode::Ipv6NotInGlobalRange,
            $parser->parseSingle('user@[IPv6:fe80::1]')->invalidReasonCode,
        );
        $this->assertFalse($parser->parseSingle('user@[8.8.8.8]')->invalid);
    }

    /**
     * A quoted word in the *middle* of an unquoted display-name phrase — atext,
     * then a quoted-string, then more atext — flushes the quoted run into the
     * parsed name (RFC 5322 §3.2.5 phrase = 1*word).
     */
    public function testDisplayNameWithMidStringQuotedWord(): void
    {
        $result = (new Parse(null, ParseOptions::rfc5322()))->parseSingle('John "The Man" Smith <j@example.com>');

        $this->assertFalse($result->invalid);
        $this->assertSame('John The Man Smith', $result->nameParsed);
        $this->assertSame('j@example.com', $result->simpleAddress);
    }

    /**
     * An unquoted local part in NFD form under rfc6531 is NFC-normalized, and the
     * display form is re-derived from the normalized value (RFC 6532 §3.1).
     */
    public function testUnquotedLocalPartIsNfcNormalized(): void
    {
        // "cafe" + U+0301 (combining acute) → NFC "café" (U+00E9)
        $nfd = "cafe\xCC\x81@example.com";
        $result = (new Parse(null, ParseOptions::rfc6531()))->parseSingle($nfd);

        $this->assertFalse($result->invalid);
        $this->assertSame("caf\u{00E9}", $result->localPartParsed);
    }

    /**
     * Every deprecated public method emits a runtime E_USER_DEPRECATED notice
     * (via symfony/deprecation-contracts' trigger_deprecation), so callers see
     * it and tools like symfony/phpunit-bridge can aggregate it.
     */
    public function testDeprecatedMethodsTriggerRuntimeDeprecations(): void
    {
        $seen = [];
        set_error_handler(static function (int $errno, string $message) use (&$seen): bool {
            if (E_USER_DEPRECATED !== $errno) {
                return false; // anything else falls through to PHPUnit's handler
            }
            $seen[] = $message;

            return true;
        });

        try {
            $opts = ParseOptions::rfc5322();
            $parser = new Parse(null, $opts);

            $parser->parse('a@b.com', false);
            Parse::getInstance();
            $parser->setOptions($opts);
            $opts->getBannedChars();
            $opts->getSeparators();
            $opts->getUseWhitespaceAsSeparator();
            $opts->getLengthLimits();
            $opts->getAllowedWhitespace();
        } finally {
            restore_error_handler();
        }

        $joined = implode("\n", $seen);
        foreach ([
            'Parse::parse()',
            'Parse::getInstance()',
            'Parse::setOptions()',
            'ParseOptions::getBannedChars()',
            'ParseOptions::getSeparators()',
            'ParseOptions::getUseWhitespaceAsSeparator()',
            'ParseOptions::getLengthLimits()',
            'ParseOptions::getAllowedWhitespace()',
        ] as $needle) {
            $this->assertStringContainsString($needle, $joined, "expected a deprecation naming {$needle}");
        }
        // trigger_deprecation prefixes the package + version.
        $this->assertStringContainsString('Since mmucklo/email-parse 4.0:', $joined);
    }

    /**
     * "0" is falsy in PHP; every accumulator must be tested against '' so a "0"
     * local part, domain, quoted word or comment is not treated as absent.
     */
    public function testFalsyZeroComponents(): void
    {
        $p = new Parse(null, ParseOptions::rfc5322());
        $this->assertSame('0@example.com', $p->parseSingle('0@example.com')->simpleAddress);
        $this->assertSame('0', $p->parseSingle('"0"@example.com')->localPartParsed);
        $this->assertSame(['0'], $p->parseSingle('a(0)@example.com')->comments);

        $batch = $p->parseMultiple('a@example.com, 0');
        $this->assertFalse($batch->success);
        $this->assertCount(2, $batch->emailAddresses);

        // Domain "0" no longer skips the FQDN gate.
        $this->assertSame(
            \Email\ParseErrorCode::FqdnRequired,
            (new Parse(null, ParseOptions::rfc5321()))->parseSingle('a@0')->invalidReasonCode,
        );
    }

    /**
     * RFC 6532 §3.2: UTF-8 is atext, so canonical() leaves a UTF-8 local part
     * unquoted. Quoting it added two octets, and a 64-octet local part then
     * failed RFC 5321 §4.5.3.1.1 on re-parse (found by the fuzzing seeds).
     */
    public function testCanonicalKeepsUtf8LocalPartUnquoted(): void
    {
        $email = str_repeat('é', 32) . '@example.com';
        foreach ([new ParseOptions(), ParseOptions::rfc6531()] as $opts) {
            $parser = new Parse(null, $opts);
            $parsed = $parser->parseSingle($email);
            $this->assertFalse($parsed->invalid);
            $this->assertSame($email, $parsed->canonical());
            $this->assertFalse($parser->parseSingle($parsed->canonical())->invalid);
        }
        $this->assertSame('"é x"@example.com', (new Parse(null, ParseOptions::rfc6531()))->parseSingle('"é x"@example.com')->canonical());
    }

    /**
     * canonical() must re-quote the decoded value: localPartParsed / nameParsed keep
     * quoted-pairs escaped, and quoting the raw form names a different mailbox.
     */
    public function testCanonicalDecodesQuotedPairs(): void
    {
        $p = new Parse(null, ParseOptions::rfc5322());
        $cases = [
            '"a\"b"@example.com' => '"a\"b"@example.com',
            '"a\\\\b"@example.com' => '"a\\\\b"@example.com',
            '"a\bc"@example.com' => 'abc@example.com',
            '"J \"Q\" P" <a@example.com>' => '"J \"Q\" P" <a@example.com>',
            // A bare backslash in a phrase is literal, so it is escaped, not decoded.
            '\ <a@example.com>' => '"\\\\" <a@example.com>',
        ];
        foreach ($cases as $in => $want) {
            $c = $p->parseSingle($in)->canonical();
            $this->assertSame($want, $c, $in);
            $this->assertSame($c, $p->parseSingle($c)->canonical(), "canonical() is idempotent for {$in}");
        }
    }

    /** An atom directly before a quoted word: a phrase in a display name, an error in a local part. */
    public function testAtomBeforeQuotedWord(): void
    {
        $p = new Parse(null, ParseOptions::rfc5322());
        $this->assertSame('Joe', $p->parseSingle('J"oe" <a@example.com>')->nameParsed);
        foreach (['a""@example.com', 'a"b"@example.com', '<a"b"@example.com>'] as $in) {
            $this->assertSame(\Email\ParseErrorCode::MisplacedQuote, $p->parseSingle($in)->invalidReasonCode, $in);
        }
    }

    /** RFC 5322 §3.4 angle-addr must close; whitespace before '>' is CFWS, not an address end. */
    public function testAngleAddrTermination(): void
    {
        $p = new Parse(null, ParseOptions::rfc5322());
        $this->assertSame(\Email\ParseErrorCode::IncompleteAddress, $p->parseSingle('<a@example.com')->invalidReasonCode);
        $this->assertSame('a@example.com', $p->parseSingle('<a@example.com  >')->simpleAddress);
        $this->assertSame(\Email\ParseErrorCode::MultipleOpeningAngle, $p->parseSingle('a@[8.8.8.8]<b@example.com>')->invalidReasonCode);

        // The normalizer runs only for addresses that survive validation.
        $calls = 0;
        $n = new Parse(null, ParseOptions::rfc5322()->withLocalPartNormalizer(function (string $l) use (&$calls): string {
            ++$calls;

            return $l;
        }));
        $n->parseSingle('<a@example.com');
        $this->assertSame(0, $calls);
    }

    /** Non-strict IDNA is nontransitional, so native intl and the polyfill encode deviations alike. */
    public function testIdnaNontransitionalWithoutStrictIdna(): void
    {
        $p = new Parse(null, ParseOptions::rfc5322()->withAllowUtf8Domain(true)->withIncludeDomainAscii(true));
        $this->assertSame('xn--strae-oqa.de', $p->parseSingle('user@straße.de')->domainAscii);
    }

    /** @return list<string> E_USER_DEPRECATED messages raised while running $fn */
    private function captureDeprecations(callable $fn): array
    {
        $seen = [];
        set_error_handler(static function (int $no, string $msg) use (&$seen): bool {
            $seen[] = $msg;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $fn();
        } finally {
            restore_error_handler();
        }

        return $seen;
    }

    /** The typed API raises no deprecation notice. */
    public function testTypedMethodsRaiseNoDeprecation(): void
    {
        $p = new Parse(null, ParseOptions::rfc5322());
        $this->assertSame([], $this->captureDeprecations(static function () use ($p): void {
            $p->parseSingle('a@example.com');
            $p->parseMultiple('a@example.com, b@example.com');
            iterator_to_array($p->parseStream(['a@example.com']));
        }));
    }

    public function testDeprecatedEntryPointsNotify(): void
    {
        $p = new Parse(null, ParseOptions::rfc5322());
        $calls = [
            'Parse::parse()' => static fn () => $p->parse('a@example.com'),
            'Parse::getInstance()' => static fn () => Parse::getInstance(),
            'Parse::setOptions()' => static fn () => $p->setOptions(ParseOptions::rfc5322()),
        ];
        foreach ($calls as $name => $call) {
            $seen = $this->captureDeprecations($call);
            $this->assertCount(1, $seen, $name);
            $this->assertStringContainsString($name . ' is deprecated', $seen[0]);
        }
    }

    /** The typed methods call the parser core directly: a parse() override does not see them. */
    public function testParseOverrideDoesNotAffectTypedMethods(): void
    {
        $p = new class () extends Parse {
            /** @return array<string, mixed> */
            public function parse(string $emails, bool $multiple = true, string $encoding = 'UTF-8'): array
            {
                throw new \LogicException('not reached');
            }
        };
        $this->assertFalse($p->parseSingle('a@example.com')->invalid);
        $this->assertTrue($p->parseMultiple('a@example.com, b@example.com')->success);
        $this->assertCount(1, iterator_to_array($p->parseStream(['a@example.com'])));
    }

    /** new Parse() with no options bans '%' and '!'; an explicit legacy ParseOptions does not. */
    public function testDefaultParserBansPercentAndBang(): void
    {
        foreach (['a%b@example.com', 'a!b@example.com'] as $in) {
            $r = (new Parse())->parseSingle($in);
            $this->assertTrue($r->invalid, $in);
            $this->assertSame(ParseErrorCode::CharacterNotAllowed, $r->invalidReasonCode, $in);
        }
        $this->assertFalse((new Parse(null, new ParseOptions()))->parseSingle('a%b@example.com')->invalid);
    }

    /** parse() defaults to $multiple = true and returns the multi-address shape. */
    public function testParseDefaultsToMultiple(): void
    {
        $p = new Parse(null, ParseOptions::rfc5322());
        $result = [];
        $this->captureDeprecations(static function () use ($p, &$result): void {
            $result = $p->parse('a@example.com b@example.com');
        });
        $this->assertTrue($result['success']);
        $this->assertCount(2, $result['email_addresses']);
    }

    public function testWithUseWhitespaceAsSeparatorAppliesValue(): void
    {
        $off = (new ParseOptions())->withUseWhitespaceAsSeparator(false);
        $this->assertFalse($off->getUseWhitespaceAsSeparator());
        $this->assertTrue($off->withUseWhitespaceAsSeparator(true)->getUseWhitespaceAsSeparator());

        $r = (new Parse(null, $off))->parseMultiple('a@example.com b@example.com');
        $this->assertFalse($r->success);
        $this->assertCount(1, $r->emailAddresses);
    }

    /** RFC 5321 §4.5.3.1.2: a domain may be 255 octets, not 256. */
    public function testDomainLengthBoundary(): void
    {
        $l = str_repeat('a', 63);
        $d255 = "$l.$l.$l." . str_repeat('b', 61) . '.c';
        $this->assertSame(255, strlen($d255));
        $p = new Parse(null, ParseOptions::rfc5322()->withLengthLimits(new LengthLimits(64, 1000, 63)));
        $this->assertFalse($p->parseSingle("a@$d255")->invalid);
        $r = $p->parseSingle("a@x$d255");
        $this->assertSame(ParseErrorCode::DomainTooLong, $r->invalidReasonCode);
    }

    /** toJson() adds no flags by default and substitutes bytes that are not UTF-8. */
    public function testToJsonDefaultsAndMalformedUtf8(): void
    {
        $p = new Parse(null, new ParseOptions());
        $addr = $p->parseSingle('<x> a@example.com');
        $this->assertStringContainsString('"original_address":"<x> a@example.com"', $addr->toJson());
        $this->assertStringNotContainsString("\n", $addr->toJson());
        $this->assertStringContainsString('"success":false', $p->parseMultiple('<x>')->toJson());

        $this->assertStringContainsString("\"original_address\":\"\u{fffd}@example.com\"", $p->parseSingle("\xff@example.com")->toJson());
        $this->assertStringContainsString("\"original_address\":\"\u{fffd}@example.com\"", $p->parseMultiple("\xff@example.com")->toJson());
    }

    /** Invalid addresses are reported to the PSR-3 logger at debug level. */
    public function testInvalidAddressIsLogged(): void
    {
        $logger = new class () extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message];
            }
        };
        (new Parse($logger, ParseOptions::rfc5322()))->parseSingle('a@@example.com');
        $this->assertNotEmpty($logger->records);
        $this->assertSame('debug', $logger->records[0][0]);
        $this->assertStringContainsString('invalid', $logger->records[0][1]);
    }

    /**
     * @return array<string, array{string, ParseOptions, ?ParseErrorCode}>
     */
    public static function gatingRulesProvider(): array
    {
        return [
            'quoted, allowed' => ['"a b"@example.com', ParseOptions::rfc5322(), null],
            'quoted, disallowed' => ['"a b"@example.com', ParseOptions::rfc5322()->withAllowQuotedString(false), ParseErrorCode::QuotedStringNotAllowed],
            'quoted obs word, disallowed' => ['"a".b@example.com', (new ParseOptions())->withAllowQuotedString(false), ParseErrorCode::QuotedStringNotAllowed],
            'unquoted, quoted disallowed' => ['a.b@example.com', ParseOptions::rfc5322()->withAllowQuotedString(false), null],
            'literal, allowed' => ['a@[8.8.8.8]', ParseOptions::rfc5322(), null],
            'literal, disallowed' => ['a@[8.8.8.8]', ParseOptions::rfc5322()->withAllowDomainLiteral(false), ParseErrorCode::DomainLiteralNotAllowed],
            'IPv6 literal, disallowed' => ['a@[IPv6:2606:4700::1]', ParseOptions::rfc5322()->withAllowDomainLiteral(false), ParseErrorCode::DomainLiteralNotAllowed],
            'bare dotted quad, disallowed' => ['a@8.8.8.8', ParseOptions::rfc5322()->withAllowDomainLiteral(false), ParseErrorCode::DomainLiteralNotAllowed],
            'U-label, rfc6531' => ['a@münchen.de', ParseOptions::rfc6531(), null],
            'U-label, legacy' => ['a@münchen.de', new ParseOptions(), null],
            'U-label, rfc5321' => ['a@münchen.de', ParseOptions::rfc5321(), ParseErrorCode::Utf8NotAllowedInDomain],
            'U-label, rfc5322' => ['a@münchen.de', ParseOptions::rfc5322(), ParseErrorCode::Utf8NotAllowedInDomain],
            'U-label, rfc2822' => ['a@münchen.de', ParseOptions::rfc2822(), ParseErrorCode::Utf8NotAllowedInDomain],
            'A-label, rfc5322' => ['a@xn--mnchen-3ya.de', ParseOptions::rfc5322(), null],
            'U-label, rfc6531 disallowed' => ['a@münchen.de', ParseOptions::rfc6531()->withAllowUtf8Domain(false), ParseErrorCode::Utf8NotAllowedInDomain],
        ];
    }

    /**
     * allowQuotedString, allowDomainLiteral and allowUtf8Domain are enforced.
     *
     * @dataProvider gatingRulesProvider
     */
    public function testGatingRulesAreEnforced(string $input, ParseOptions $options, ?ParseErrorCode $expected): void
    {
        $r = (new Parse(null, $options))->parseSingle($input);
        $this->assertSame($expected !== null, $r->invalid, $input);
        $this->assertSame($expected, $r->invalidReasonCode, $input);
    }

    /**
     * @return iterable<string, array{string, ParseOptions, ?ParseErrorCode}>
     */
    public static function mixedWordsAndStrayAngleProvider(): iterable
    {
        $mixed = ['"a".b@a.co', 'b."a"@a.co', '"a"."b"@a.co', '<"a".b@a.co>', 'J <a."b"@a.co>'];
        // RFC 5321 §4.1.2: a Quoted-string is the whole Local-part.
        foreach (['rfc5321' => ParseOptions::rfc5321(), 'rfc6531' => ParseOptions::rfc6531()] as $name => $o) {
            foreach ($mixed as $in) {
                yield "{$name} rejects {$in}" => [$in, $o, ParseErrorCode::ObsLocalPartNotAllowed];
            }
            yield "{$name} with obs-local-part accepts mixed words" => ['"a".b@a.co', $o->withAllowObsLocalPart(true), null];
            yield "{$name} accepts a whole quoted local part" => ['"a.b"@a.co', $o, null];
            yield "{$name} accepts a quoted display name" => ['"J. Doe" <a@a.co>', $o, null];
        }
        // RFC 5322 §3.4.1 obs-local-part word *("." word) stays valid.
        foreach (['rfc5322' => ParseOptions::rfc5322(), 'rfc2822' => ParseOptions::rfc2822(), 'legacy' => new ParseOptions()] as $name => $o) {
            foreach ($mixed as $in) {
                yield "{$name} accepts {$in}" => [$in, $o, null];
            }
        }
        // RFC 5322 §3.4: '>' only closes an angle-addr, on every preset.
        $all = ['legacy' => new ParseOptions(), 'rfc5321' => ParseOptions::rfc5321(), 'rfc5322' => ParseOptions::rfc5322(),
            'rfc6531' => ParseOptions::rfc6531(), 'rfc2822' => ParseOptions::rfc2822()];
        foreach ($all as $name => $o) {
            foreach (['a@b.co>', 'a@b.co>>', 'a@[1.1.1.1]>', 'a>@b.co', '<a@b.co>>'] as $in) {
                yield "{$name} rejects {$in}" => [$in, $o, ParseErrorCode::UnmatchedClosingAngle];
            }
            yield "{$name} accepts <a@b.co>" => ['<a@b.co>', $o, null];
            yield "{$name} accepts J <a@b.co>" => ['J <a@b.co>', $o, null];
        }
    }

    /**
     * @dataProvider mixedWordsAndStrayAngleProvider
     */
    public function testMixedWordsAndStrayAngle(string $input, ParseOptions $options, ?ParseErrorCode $expected): void
    {
        $r = (new Parse(null, $options))->parseSingle($input);
        $this->assertSame($expected !== null, $r->invalid, $input);
        $this->assertSame($expected, $r->invalidReasonCode, $input);
    }

    public function testStrayAngleAfterWhitespaceIsItsOwnInvalidAddress(): void
    {
        $r = (new Parse(null, ParseOptions::rfc5322()))->parseMultiple('a@b.co >');
        $this->assertCount(2, $r->emailAddresses);
        $this->assertFalse($r->emailAddresses[0]->invalid);
        $this->assertSame(ParseErrorCode::UnmatchedClosingAngle, $r->emailAddresses[1]->invalidReasonCode);
    }

    /**
     * @return iterable<string, array{string, ParseOptions, bool}>
     */
    public static function nameWithoutAngleAddrProvider(): iterable
    {
        $bare = ['J x@a.co', 'J D x@a.co', '"J" x@a.co', '"" x@a.co', '""(c) x@a.co', 'J (c) x@a.co', 'J "x" @a.co'];
        // RFC 5322 §3.4: mailbox = name-addr / addr-spec.
        foreach (['rfc5321' => ParseOptions::rfc5321(), 'rfc6531' => ParseOptions::rfc6531(), 'rfc5322' => ParseOptions::rfc5322()] as $name => $o) {
            foreach ($bare as $in) {
                yield "{$name} rejects {$in}" => [$in, $o, true];
            }
            foreach (['x@a.co', ' x@a.co', '(c) x@a.co', 'x@a.co (c)', 'x @a.co', '"x" @a.co', '<x@a.co>', 'J <x@a.co>', '"J" <x@a.co>', '"" <x@a.co>'] as $in) {
                yield "{$name} accepts {$in}" => [$in, $o, false];
            }
            yield "{$name} with the option on" => ['J x@a.co', $o->withAllowNameWithoutAngleAddr(true), false];
        }
        foreach (['rfc2822' => ParseOptions::rfc2822(), 'legacy' => new ParseOptions()] as $name => $o) {
            yield "{$name} accepts a bare name" => ['J x@a.co', $o, false];
            yield "{$name} with the option off" => ['J x@a.co', $o->withAllowNameWithoutAngleAddr(false), true];
        }
    }

    /**
     * @dataProvider nameWithoutAngleAddrProvider
     */
    public function testNameWithoutAngleAddr(string $input, ParseOptions $options, bool $rejected): void
    {
        $r = (new Parse(null, $options))->parseSingle($input);
        $this->assertSame($rejected, $r->invalid, $input);
        $this->assertSame($rejected ? ParseErrorCode::NameWithoutAngleAddr : null, $r->invalidReasonCode, $input);
    }

    /**
     * RFC 5322 §3.2.4: quoted-string = [CFWS] DQUOTE … DQUOTE [CFWS].
     */
    public function testWhitespaceBetweenQuotedLocalPartAndAt(): void
    {
        foreach ([ParseOptions::rfc5321(), ParseOptions::rfc6531(), ParseOptions::rfc5322(), ParseOptions::rfc2822(), new ParseOptions()] as $o) {
            foreach (['"x y" @a.co', '"x y"  @a.co', '"x y" (c) @a.co'] as $in) {
                $r = (new Parse(null, $o))->parseSingle($in);
                $this->assertFalse($r->invalid, $in);
                $this->assertSame('"x y"@a.co', $r->simpleAddress, $in);
                $this->assertSame('', $r->name, $in);
            }
        }
        $r = (new Parse(null, ParseOptions::rfc2822()))->parseSingle('J "x" @a.co');
        $this->assertSame('J', $r->name);
        $this->assertSame('"x"@a.co', $r->simpleAddress);
    }

    public function testNameWithoutAngleAddrIsTrackedPerAddress(): void
    {
        $r = (new Parse(null, ParseOptions::rfc5322()))->parseMultiple('J <a@b.co>, K c@d.co, e@f.co');
        $this->assertSame([false, true, false], array_map(static function ($a) {
            return $a->invalid;
        }, $r->emailAddresses));
    }

    /**
     * CFWS in names, angle-addr and domains (RFC 5322 §3.2.2-3.4).
     *
     * @return iterable<string, array{string, ?ParseErrorCode, string}>
     */
    public static function cfwsProvider(): iterable
    {
        $rejected = [
            'a@goo(c)gle.com' => ParseErrorCode::AtextAfterComment,
            'J <a@goo(c)gle.com>' => ParseErrorCode::AtextAfterComment,
            'a@goo(c)(d)gle.com' => ParseErrorCode::AtextAfterComment,
            '."q"<"q"@a.co>' => ParseErrorCode::UnquotedPeriodInDisplayName,
            '<"" a@a.co>' => ParseErrorCode::WhitespaceInAddress,
            '<a (c) b@a.co>' => ParseErrorCode::WhitespaceInAddress,
            '<a (c)b@a.co>' => ParseErrorCode::AtextAfterComment,
        ];
        foreach ($rejected as $in => $code) {
            yield "rejects {$in}" => [$in, $code, ''];
        }
        $accepted = [
            'a@ (c)b.co' => 'a@b.co',
            'a@(c) b.co' => 'a@b.co',
            'a@ (c)[1.1.1.1]' => 'a@[1.1.1.1]',
            'a@b.co(c)' => 'a@b.co',
            'a@b(c).co' => 'a@b.co',
            '<a (c)@b.co>' => 'a@b.co',
            '< (c)a@b.co>' => 'a@b.co',
            '<"q" (c)@b.co>' => '"q"@b.co',
        ];
        foreach ($accepted as $in => $address) {
            yield "accepts {$in}" => [$in, null, $address];
        }
    }

    /**
     * @dataProvider cfwsProvider
     */
    public function testCfwsPlacement(string $input, ?ParseErrorCode $code, string $address): void
    {
        foreach ([ParseOptions::rfc5321(), ParseOptions::rfc6531(), ParseOptions::rfc5322(), ParseOptions::rfc2822(), new ParseOptions()] as $o) {
            $r = (new Parse(null, $o))->parseSingle($input);
            $this->assertSame($code, $r->invalidReasonCode, $input);
            if ($code === null) {
                $this->assertSame($address, $r->simpleAddress, $input);
            }
        }
    }

    /**
     * Dot rules hold across CFWS: `"a". @b` ends with a dot, `a.(c)."b"@c` doubles one.
     */
    public function testDotPlacementAcrossCfws(): void
    {
        $parser = new Parse(null, ParseOptions::rfc5322());
        foreach (['"a". @b.co', '"a".(c)@b.co', '<"a".(c)@b.co>'] as $in) {
            $this->assertSame(ParseErrorCode::LocalPartContainsInvalidChars, $parser->parseSingle($in)->invalidReasonCode, $in);
        }
        foreach (['a.(c)."b"@b.co', '"a".(c).b@b.co', '<a.(c)."b"@b.co>'] as $in) {
            $this->assertSame(ParseErrorCode::ConsecutiveDots, $parser->parseSingle($in)->invalidReasonCode, $in);
        }
    }

    public function testStrictMultiWhitespaceStillRejectsFoldsAroundComments(): void
    {
        $parser = new Parse(null, ParseOptions::rfc5322()->withStrictMultiWhitespace(true));
        foreach (['<a (c)@b.co>', 'a@ (c)b.co'] as $in) {
            $this->assertFalse($parser->parseMultiple($in)->success, $in);
        }
    }

    /**
     * RFC 5322 §4.4 obs-route = obs-domain-list ":".
     */
    public function testObsRouteMustBeADomainList(): void
    {
        $parser = new Parse(null, ParseOptions::rfc5322());
        foreach (['<@h:a@b.co>', '<@h.co,@i.co:a@b.co>', '<@h.co, @i.co:a@b.co>', '<@h,,@i:a@b.co>', '<@h (c):a@b.co>', '<@[1.1.1.1]:a@b.co>'] as $in) {
            $this->assertSame('a@b.co', $parser->parseSingle($in)->simpleAddress, $in);
        }
        foreach (['<@:a@b.co>', '<@"junk:a@b.co>', '<@"junk (:a@b.co>', '<@h i:a@b.co>', '<@h,i:a@b.co>', '<@h.:a@b.co>', '<@h@i:a@b.co>'] as $in) {
            $this->assertSame(ParseErrorCode::DomainInvalid, $parser->parseSingle($in)->invalidReasonCode, $in);
        }
    }

    /** Recovery from a bad source route keeps track of its quotes and comments. */
    public function testRecoveryFromBadObsRouteIgnoresQuotedAndCommentText(): void
    {
        $lists = [
            '<@a.com "note: evil@e.com x" <b@c.com>' => ['b@c.com'],
            '<@a.com (x "y) "note: evil@e.com x" <b@c.com>' => ['b@c.com'],
            "<@a.com(caf\xE9, evil@e.com, x):u@h.com>, k@y.co" => ['k@y.co'],
            '<@"a:b">, c@d.com' => ['c@d.com'],
        ];
        foreach ([ParseOptions::rfc5322(), ParseOptions::rfc2822()] as $o) {
            foreach ($lists as $in => $expected) {
                $valid = [];
                foreach ((new Parse(null, $o))->parseMultiple($in)->emailAddresses as $a) {
                    if (!$a->invalid) {
                        $valid[] = $a->simpleAddress;
                    }
                }
                $this->assertSame($expected, $valid, (string) json_encode($in, JSON_PARTIAL_OUTPUT_ON_ERROR));
            }
        }
    }

    /** RFC 5322 §4.4: a separator belongs to a source route only if the route reaches its ':' or '>'. */
    public function testUnclosedObsRouteDoesNotSwallowTheList(): void
    {
        $cases = [
            '<@x, a@b.com, c@d.com' => ['a@b.com', 'c@d.com'],
            '<@x a@b.com' => ['a@b.com'],
            '<@x, "n: m" <a@b.com>' => ['a@b.com'],
            '<@x, <a@b.com>' => ['a@b.com'],
            '<@x, (:\\)>) a@b.com' => ['a@b.com'],
            '<@x, a@[8.8.8.8]' => ['a@[8.8.8.8]'],
            '<@x, @y:a@b.com>, c@d.com' => ['a@b.com', 'c@d.com'],
            '<@x,,(<") @y:a@b.com>, c@d.com' => ['a@b.com', 'c@d.com'],
        ];
        foreach ([ParseOptions::rfc5322(), ParseOptions::rfc2822()] as $o) {
            foreach ($cases as $in => $want) {
                $valid = [];
                foreach ((new Parse(null, $o))->parseMultiple($in)->emailAddresses as $a) {
                    if (!$a->invalid) {
                        $valid[] = $a->simpleAddress;
                    }
                }
                $this->assertSame($want, $valid, $in);
            }
        }
    }

    /** RFC 5322 §3.4.1: '(' in a route's domain-literal is dtext, so it hides no UTF-8 domain. */
    public function testObsRouteUtf8CheckSeesPastLiterals(): void
    {
        foreach ([ParseOptions::rfc5322(), ParseOptions::rfc2822()] as $o) {
            $ascii = new Parse(null, $o->withAllowUtf8Domain(false));
            $utf8 = new Parse(null, $o->withAllowUtf8Domain(true));
            foreach (['<@[(],@é,@[)]:a@b.co>', '<@é:a@b.co>', '<@x(é),@é:a@b.co>'] as $in) {
                $this->assertSame(ParseErrorCode::DomainInvalid, $ascii->parseSingle($in)->invalidReasonCode, $in);
                $this->assertFalse($utf8->parseSingle($in)->invalid, $in);
            }
            foreach (['<@x(é):a@b.co>', '<@x((é[)\\)),@[(]:a@b.co>'] as $in) {
                $this->assertFalse($ascii->parseSingle($in)->invalid, $in);
            }
        }
    }

    /** RFC 5322 §2.2: a bare CR or LF joins no two name words, with or without a comment between them. */
    public function testLineBreakBeforeCommentInDisplayName(): void
    {
        foreach ([ParseOptions::rfc5321(), ParseOptions::rfc5322(), ParseOptions::rfc6531(), ParseOptions::rfc2822(), new ParseOptions()] as $o) {
            $p = new Parse(null, $o->withTrimSingleAddressWhitespace(true));
            foreach (["a\r(c)b<a@a.de>", "a\n(c)b<a@a.de>", "a(c)\r(d)b<a@a.de>", "a\r\n(c) b <a@a.de>", "\"a\"\n(c)\"b\"<a@a.de>", "a \n (c)b<a@a.de>"] as $in) {
                foreach ([$p->parseMultiple($in)->emailAddresses[0], $p->parseSingle($in)] as $a) {
                    $this->assertTrue($a->invalid, json_encode($in) ?: '');
                    $this->assertSame('Line break in display name', $a->invalidReason);
                }
            }
            // A fold, or a break that joins no words.
            foreach (["a\r\n (c)b <a@a.de>" => 'a b', "a\n(c)<a@a.de>" => 'a', "\n(c)a <a@a.de>" => 'a', "a\n(c)@a.de" => ''] as $in => $name) {
                $a = $p->parseMultiple($in)->emailAddresses[0];
                $this->assertSame([false, $name, 'a@a.de'], [$a->invalid, $a->nameParsed, $a->simpleAddress], json_encode($in) ?: '');
            }
        }
    }

    /** RFC 5322 §4.4 obs-local-part: a fold before the '.' is CFWS like any other. */
    public function testFoldBeforeObsLocalPartDot(): void
    {
        $list = new Parse(null, ParseOptions::rfc2822());
        $one = new Parse(null, ParseOptions::rfc2822()->withTrimSingleAddressWhitespace(true));
        $in = "john\r\n .smith@example.com";
        $this->assertSame('john.smith@example.com', $list->parseMultiple($in)->emailAddresses[0]->address);
        $this->assertSame('john.smith@example.com', $one->parseSingle($in)->address);
        // A bare LF is a separator, not a fold.
        $this->assertTrue($list->parseMultiple("john\n.smith@example.com")->emailAddresses[0]->invalid);
    }

    /** RFC 5321 §4.1.3: an embedded IPv4 is another spelling of the same address. */
    public function testEmbeddedIpv4IsJudgedLikeItsHexForm(): void
    {
        $p = new Parse(null, ParseOptions::rfc5321());
        foreach (['2607:f8b0::1.2.3.4' => '2607:f8b0::102:304', '::ffff:8.8.8.8' => '::ffff:808:808', '2001:db8::8.8.8.8' => '2001:db8::808:808'] as $dotted => $hex) {
            $this->assertSame($p->parseSingle("a@[IPv6:{$hex}]")->invalid, $p->parseSingle("a@[IPv6:{$dotted}]")->invalid, $dotted);
        }
        $this->assertFalse($p->parseSingle('a@[IPv6:2607:f8b0::1.2.3.4]')->invalid);
    }

    /** Output forms keep the quotes the parser needs to read them back. */
    public function testOutputKeepsNeededQuotes(): void
    {
        $domain = implode('.', array_fill(0, 4, str_repeat('d', 61))) . '.c';
        $cases = [
            ['"/a"@b.co', '"/a"@b.co', '"/a"@b.co'],
            ['"|b" <a@b.co>', '"|b" <a@b.co>', '"|b" <a@b.co>'],
            ['"/b" c <a@b.co>', '"/b c" <a@b.co>', '"/b c" <a@b.co>'],
            ['" a" b <a@b.co>', '" a b" <a@b.co>', '" a b" <a@b.co>'],
            ['a "/b" <a@b.co>', null, 'a /b <a@b.co>'],
            ["a..b@{$domain}", "a..b@{$domain}", "a..b@{$domain}"], // RFC 5321 §4.5.3.1.3
        ];
        $p = new Parse(null, ParseOptions::rfc2822());
        foreach ($cases as [$in, $address, $canonical]) {
            $a = $p->parseSingle($in);
            $this->assertSame($address ?? $a->address, $a->address);
            $this->assertSame($canonical, $a->canonical());
            foreach ([$a->address, $a->canonical()] as $out) {
                $b = $p->parseSingle($out);
                $this->assertSame([false, $a->nameParsed, $a->simpleAddress], [$b->invalid, $b->nameParsed, $b->simpleAddress], $out);
            }
        }
        // Banned characters are refused outside quotes.
        $this->assertSame('"50% off" <a@b.co>', (new Parse())->parseSingle('"50%" off <a@b.co>')->address);
    }

    /** RFC 5322 §3.4.1: a separator in a domain-literal is dtext; a '[' with no ']' opens none. */
    public function testRecoveryKeepsDomainLiteralsWhole(): void
    {
        $cases = [ // list => [valid by default, valid with separatorEndsDomainLiteral]
            'a@b@[1,evil@e.com,2], k@y.co' => [['k@y.co'], ['evil@e.com', 'k@y.co']],
            'a@b@[1 evil@e.com 2] k@y.co' => [['k@y.co'], ['evil@e.com']],
            "a@b@[1\r\n evil@e.com 2], k@y.co" => [['k@y.co'], ['evil@e.com', 'k@y.co']],
            'x@@[1,(], k@y.co' => [['k@y.co'], []],
            "a@[\xE9,evil@e.com,2], k@y.co" => [['k@y.co'], ['evil@e.com', 'k@y.co']],
            // not a literal
            'x@@[(u, evil@e.com, v), k@y.co' => [['k@y.co'], ['evil@e.com', 'k@y.co']],
            'a@b@[1, k@y.co' => [['k@y.co'], ['k@y.co']],
            "a@[\xE9, k@y.co" => [['k@y.co'], ['k@y.co']],
            'a@b@[1, k@y.co, b@[8.8.8.8]' => [['k@y.co', 'b@[8.8.8.8]'], ['k@y.co', 'b@[8.8.8.8]']],
            "a@b@[1\nk@y.co\n2]" => [['k@y.co'], ['k@y.co']],
        ];
        foreach ([ParseOptions::rfc5321(), ParseOptions::rfc5322(), ParseOptions::rfc6531(), ParseOptions::rfc2822(), new ParseOptions()] as $o) {
            foreach ($cases as $in => $expected) {
                foreach ($expected as $on => $want) {
                    $valid = [];
                    foreach ((new Parse(null, $o->withSeparatorEndsDomainLiteral((bool) $on)))->parseMultiple($in)->emailAddresses as $a) {
                        if (!$a->invalid) {
                            $valid[] = $a->simpleAddress;
                        }
                    }
                    $this->assertSame($want, $valid, $on . ' ' . json_encode($in, JSON_PARTIAL_OUTPUT_ON_ERROR));
                }
            }
        }
    }

    /**
     * RFC 5321 §4.1.2 / RFC 5322 §3.2.1: a backslash does not make a control legal in a comment.
     */
    public function testEscapedControlInCommentIsRejected(): void
    {
        foreach ([ParseOptions::rfc5321(), ParseOptions::rfc6531(), ParseOptions::rfc5322()] as $o) {
            foreach (["(\\\x01)a@b.co", "a@b.co(\\\n)", "(\\\x7f)a@b.co", "(x(\\\r))a@b.co"] as $in) {
                $this->assertSame(ParseErrorCode::ControlCharInComment, (new Parse(null, $o))->parseSingle($in)->invalidReasonCode, (string) json_encode($in));
            }
            foreach (["(\\\t)a@b.co" => "\t", '(\))a@b.co' => ')', '(\\\\)a@b.co' => '\\'] as $in => $comment) {
                $this->assertSame([$comment], (new Parse(null, $o))->parseSingle($in)->comments, $in);
            }
        }
        $c1 = "(\\\u{85})a@b.co";
        $this->assertSame(ParseErrorCode::ControlCharInComment, (new Parse(null, ParseOptions::rfc6531()))->parseSingle($c1)->invalidReasonCode);
        $this->assertFalse((new Parse(null, ParseOptions::rfc2822()))->parseSingle("(\\\x01)a@b.co")->invalid);
    }

    private static function single(string $in, ?ParseOptions $o = null): \Email\ParsedEmailAddress
    {
        return (new Parse(null, $o ?? ParseOptions::rfc5322()))->parseSingle($in);
    }

    /** @return array<int, string> The simple address of each valid entry. */
    private static function valid(string $in, ?ParseOptions $o = null): array
    {
        $found = [];
        foreach ((new Parse(null, $o ?? ParseOptions::rfc5322()))->parseMultiple($in)->emailAddresses as $a) {
            if (!$a->invalid) {
                $found[] = $a->simpleAddress;
            }
        }

        return $found;
    }

    /** @return array<string, array{ParseOptions}> */
    public function presetProvider(): array
    {
        return [
            'legacy' => [new ParseOptions()],
            'rfc5321' => [ParseOptions::rfc5321()],
            'rfc5322' => [ParseOptions::rfc5322()],
            'rfc6531' => [ParseOptions::rfc6531()],
            'rfc2822' => [ParseOptions::rfc2822()],
        ];
    }

    /**
     * RFC 5322 §3.2.3: whitespace ends an atom; it never joins two into another domain.
     *
     * @dataProvider presetProvider
     */
    public function testWhitespaceNeverJoinsDomainText(ParseOptions $preset): void
    {
        $o = $preset->withUseWhitespaceAsSeparator(false);
        foreach (['a@bank.com .evil.org', 'a@example.co m', '<a@b.com>junk ', "a@b.com\tc"] as $in) {
            $this->assertTrue(self::single($in, $o)->invalid, $in);
            $this->assertSame([], self::valid($in, $o), $in);
        }
        $this->assertSame([], self::valid("a@b.com\nc.d", $o));
        $this->assertSame('"q"@x.co', self::single('"q"@x.co ', $o)->simpleAddress);
        $this->assertSame(['a@b.co', 'c@d.co'], self::valid('a@b.co , c@d.co ', $o));
    }

    /**
     * RFC 5322 §4.4 obs-mbox-list allows empty elements, and a bad element ends at its separator.
     *
     * @dataProvider presetProvider
     */
    public function testBadOrEmptyListElementKeepsItsNeighbours(ParseOptions $preset): void
    {
        foreach ([true, false] as $whitespace) {
            $o = $preset->withUseWhitespaceAsSeparator($whitespace);
            $this->assertSame(['a@b.co', 'c@d.co'], self::valid('a@b.co,,c@d.co', $o));
            $this->assertSame(['a@b.co', 'c@d.co'], self::valid('a@b.co, , c@d.co', $o));
            $this->assertSame(['a@b.co'], self::valid(',a@b.co', $o));
            $this->assertSame(['ok@y.co'], self::valid('foo,ok@y.co', $o));
            $this->assertSame(['ok@y.co'], self::valid('foo, ok@y.co', $o));
            $this->assertSame(['ok@y.co'], self::valid('bad@@x.co , ok@y.co', $o));
        }
        $p = new Parse(null, $preset);
        $this->assertTrue($p->parseMultiple('a@b.co,,c@d.co,(c),')->success);
        $list = $p->parseMultiple('x,Bob Smith <c@d.com>')->emailAddresses;
        $this->assertSame(['x', 'Bob Smith <c@d.com>'], [$list[0]->originalAddress, $list[1]->originalAddress]);
        $this->assertSame('Bob Smith', $list[1]->nameParsed);
    }

    public function testEveryNonEmptyElementYieldsAnEntry(): void
    {
        $p = new Parse(null, ParseOptions::rfc5322());
        foreach (['@x.com', 'John ', 'John <', 'John'] as $in) {
            $r = $p->parseMultiple($in);
            $this->assertCount(1, $r->emailAddresses, $in);
            $this->assertTrue($r->emailAddresses[0]->invalid, $in);
            $this->assertSame('Invalid email address', $r->reason, $in);
            $this->assertCount(1, iterator_to_array($p->parseStream([$in]), false), $in);
        }
        $this->assertSame('Invalid email addresses', $p->parseMultiple('foo, bar')->reason);
        foreach ([',', ',,', '(c)', '(c),', ' , (c)'] as $in) {
            $r = $p->parseMultiple($in);
            $this->assertSame([false, 'No email addresses found', []], [$r->success, $r->reason, $r->emailAddresses], $in);
        }
        $this->assertCount(1, $p->parseMultiple('(c), a@b.co')->emailAddresses);
        $this->assertTrue($p->parseSingle('(c)')->invalid);
    }

    /**
     * RFC 5322 §3.2.2, §3.2.4: a separator inside a comment or quoted-string is content,
     * after an error as before it.
     */
    public function testRecoveryNeverStartsInsideQuotesOrComments(): void
    {
        $this->assertSame(['a@b.com'], self::valid('J. "hi evil@e.com bye" <a@b.com>'));
        $this->assertSame(['e@f.com'], self::valid("\"\x01 c@d.com \" <e@f.com>"));
        $this->assertSame([], self::valid("(\x01 x@y.co )"));
        $this->assertSame(['k@y.co'], self::valid('x@@y.co(cc, boss@corp.com, z), k@y.co'));
        $this->assertSame(['k@y.co'], self::valid('x@@y.co(a (b, e@e.com) \), f@f.com), k@y.co'));
        $this->assertSame(['k@y.co'], self::valid('x@@y.co"a\", e@e.com", k@y.co'));
        $this->assertSame(['k@y.co'], self::valid('x@y.co"a, e@e.com", k@y.co'));
        // `"` and `(` are plain characters in a domain literal.
        foreach (['[(], k@y.co', 'a@b.co["], k@y.co', "a@[\xE9(], k@y.co", 'x@@[(], k@y.co'] as $in) {
            $this->assertSame(['k@y.co'], self::valid($in), $in);
        }
        // A quote that nothing closes is an ordinary character of the bad entry.
        $this->assertSame(['k@y.co'], self::valid('x@@y.co", k@y.co'));
        $this->assertSame([], self::valid('bad@@x (see, evil@e.com, now)', ParseOptions::rfc5322()->withUseWhitespaceAsSeparator(false)));
    }

    /**
     * RFC 5322 §2.2.3: CRLF before WSP is a fold and not part of the text.
     */
    public function testFoldedNamesAndCommentsInLists(): void
    {
        foreach ($this->presetProvider() as [$o]) {
            $this->assertSame(['c@d.co'], self::valid("\"a\r\n evil@y.co b\" <c@d.co>", $o));
            $this->assertSame(['c@d.co'], self::valid("(a\r\n evil@y.co b) c@d.co", $o));
            foreach (["\"John\r\n Doe\" <j@x.co>", "John\r\n Doe <j@x.co>"] as $in) {
                $a = (new Parse(null, $o))->parseMultiple($in)->emailAddresses[0];
                $this->assertSame(['John Doe', 'j@x.co'], [$a->nameParsed, $a->simpleAddress], $in);
            }
        }
        // No WSP after the CRLF, or a backslash before it: not a fold.
        foreach (["\"John\r\nDoe\" <j@x.co>", "\"John\\\r\n Doe\" <j@x.co>"] as $in) {
            $list = (new Parse(null, ParseOptions::rfc5322()))->parseMultiple($in)->emailAddresses;
            $this->assertSame(ParseErrorCode::InvalidCharInQuotedString, $list[0]->invalidReasonCode);
            $this->assertSame('j@x.co', $list[1]->address);
        }
    }

    public function testLineBreakInDisplayNameIsRejected(): void
    {
        foreach ($this->presetProvider() as [$o]) {
            $in = "X\r\nBcc: <x@y.co>";
            $this->assertSame(ParseErrorCode::InvalidDisplayNamePhrase, self::single($in, $o)->invalidReasonCode);
            $list = (new Parse(null, $o))->parseMultiple($in)->emailAddresses;
            $this->assertSame(['X', ParseErrorCode::InvalidDisplayNamePhrase], [$list[0]->originalAddress, $list[0]->invalidReasonCode]);
            $this->assertSame('Bcc: <x@y.co>', $list[1]->address);
            $this->assertSame([], self::valid($in, $o->withUseWhitespaceAsSeparator(false)));
            // A line ending before '<' never reaches the name.
            $this->assertSame('John Doe', (new Parse(null, $o))->parseMultiple("John Doe\n<j@x.co>")->emailAddresses[0]->nameParsed);
        }
        $this->assertSame(ParseErrorCode::InvalidDisplayNamePhrase, self::single("\x18\"Doe\" <a@b.com>")->invalidReasonCode);
        $this->assertFalse(self::single("\x18 <a@b.com>", new ParseOptions())->invalid);
    }

    /**
     * RFC 5322 §3.2.5: `address` and canonical() parse back to the same mailbox and name.
     *
     * @dataProvider presetProvider
     */
    public function testRenderedAddressParsesBack(ParseOptions $o): void
    {
        $names = [
            '"v@e.co," X' => 'v@e.co, X', '"ceo@bank.com" Bob' => 'ceo@bank.com Bob', '"a\"b" c' => 'a\"b c', '"a\ "' => 'a',
            '"b"\\' => 'b\\\\', 'a\b "c"' => 'a\\\\b c', '0' => '0', '"John"Doe' => 'JohnDoe', '"A""B"' => 'AB',
            '(c) John' => 'John', 'John (c)Smith' => 'John Smith', 'John(c)Doe' => 'John Doe', '"John" Doe' => 'John Doe',
            'a\b(c)d\e "f"' => 'a\\\\b d\\\\e f',
        ];
        foreach ($names as $in => $name) {
            $a = self::single("$in <x@y.co>", $o);
            $this->assertSame([null, $name, 'x@y.co'], [$a->invalidReason, $a->nameParsed, $a->simpleAddress], (string) $in);
            foreach ([$a->address, $a->canonical()] as $form) {
                $this->assertSame(['x@y.co'], self::valid($form, $o), $form);
                $this->assertSame($a->canonical(), self::single($form, $o)->canonical(), $form);
            }
        }
        $this->assertSame('0 <x@y.co>', self::single('0 <x@y.co>', $o)->address);
        $this->assertSame('John Doe <x@y.co>', self::single('"John" Doe <x@y.co>', $o)->address);
    }

    public function testCanonicalLocalPartForms(): void
    {
        $this->assertSame("\"a\x01\"@b.com", self::single("\"a\x01\"@b.com", ParseOptions::rfc2822())->canonical());
        $long = str_repeat('a', 63) . '.@b.co';
        $this->assertSame($long, self::single($long, new ParseOptions())->canonical());
        $this->assertSame('"a."@b.co', self::single('a.@b.co', new ParseOptions())->canonical());
        $this->assertSame("\"a\u{a0}b\"@b.co", self::single("\"a\u{a0}b\"@b.co", ParseOptions::rfc6531())->canonical());
    }

    public function testObsLocalPartWithSpaceBeforeDot(): void
    {
        $this->assertSame('john.smith@example.com', self::single('john .smith@example.com', ParseOptions::rfc2822())->simpleAddress);
        $this->assertTrue(self::single('john .smith@example.com')->invalid);
    }

    /** A phrase is checked word by word (RFC 5322 §3.2.5). */
    public function testDisplayNamePhraseChecksEveryUnquotedWord(): void
    {
        $o = ParseOptions::rfc5322()->withValidateDisplayNamePhrase(true);
        $this->assertSame(ParseErrorCode::InvalidDisplayNamePhrase, self::single('a: "b" <x@y.co>', $o)->invalidReasonCode);
        $this->assertFalse(self::single('"A, B" C <a@b.com>', $o)->invalid);
    }

    /**
     * RFC 3629 §3, RFC 6532 §3.1: a stray byte is an error and takes no delimiter with it.
     *
     * @dataProvider presetProvider
     */
    public function testMalformedUtf8(ParseOptions $o): void
    {
        $this->assertSame(['b@c.co'], self::valid("jos\xE9,b@c.co", $o));
        $this->assertSame(['c@d.co'], self::valid("\"J\xE9, x@y.co\" z@z.co@, c@d.co", $o));
        foreach (["\"\xC3\" <x@evil.com>, \"@b.com", "\"\xFF\"@b.com", "\"\xC2\x85\xFF\"@b.co", "\xE2\x82@b.co", "(\xE9)a@b.co", "a@\xF0\x9F.co"] as $in) {
            $a = self::single($in, $o);
            $this->assertSame([ParseErrorCode::InvalidUtf8Encoding, $in], [$a->invalidReasonCode, $a->originalAddress]);
        }
        // Ignored text is not read.
        $this->assertSame('a@b.co', self::single("a@b.co \xE9", $o->withAllowTextAfterAddress(true))->simpleAddress);
    }

    /** RFC 6531 §3.3 atext takes UTF8-non-ascii; invisible and spacing characters stay out. */
    public function testUtf8LocalParts(): void
    {
        $o = ParseOptions::rfc6531();
        foreach (["\u{939}\u{93f}\u{928}\u{94d}\u{926}\u{940}@b.com", "\u{1F600}@b.com", "o\u{2019}neil@b.com", "\u{915}\u{94d}\u{200d}\u{937}@b.com"] as $in) {
            $this->assertSame($in, self::single($in, $o)->canonical(), $in);
        }
        $this->assertSame("\u{1F600}@b.co", self::single("\"\u{1F600}\"@b.co", $o)->canonical());
        foreach (["a\u{a0}b", "a\u{200b}b", "a\u{202e}b", "a\u{85}b", "a\u{2028}b"] as $local) {
            $this->assertTrue(self::single("$local@b.com", $o)->invalid);
        }
        // NFC inside quotes; a backslash before a letter that composed is dropped.
        $this->assertSame("\u{e9} x", self::single("\"e\u{301} x\"@b.com", $o)->localPartParsed);
        $this->assertSame("\u{e9}\\\"x", self::single("\"\\e\u{301}\\\"x\"@b.com", $o)->localPartParsed);
    }

    /** The IP rules apply to the address a domain stands for, however it is written. */
    public function testIpCheckCannotBeBypassed(): void
    {
        foreach ([new ParseOptions(), ParseOptions::rfc6531()] as $o) {
            foreach (["a@\u{ff11}\u{ff12}\u{ff17}.0.0.1", "a@127.0.0\u{ff0e}1", 'a@127.0.0.1'] as $in) {
                $this->assertSame(ParseErrorCode::IpNotInGlobalRange, self::single($in, $o)->invalidReasonCode, $in);
            }
            $this->assertSame('8.8.8.8', self::single("a@\u{ff18}.8.8.8", $o)->ip);
        }
        foreach ([new ParseOptions(), ParseOptions::rfc2822()] as $o) {
            $this->assertSame(ParseErrorCode::IpNotInGlobalRange, self::single('a@127.0.0.1.', $o)->invalidReasonCode);
        }
        $smtp = ParseOptions::rfc5321();
        foreach (['192.0.2.1', '100.64.0.1', '100.127.255.255', '10.0.0.1', '172.31.0.1', '198.19.0.1', '240.0.0.1', '0.0.0.1'] as $ip) {
            $this->assertSame(ParseErrorCode::IpNotInGlobalRange, self::single("a@[$ip]", $smtp)->invalidReasonCode, $ip);
        }
        foreach (['::1', '::', '::ffff:7f00:1', '0:0:0:0:0:ffff:127.0.0.1', '::ffff:8.8.8.8', '2001:db8::1', '2001:1::1', 'fc00::1', 'fdff::1', 'fe80::1', '100::1'] as $ip) {
            $this->assertSame(ParseErrorCode::Ipv6NotInGlobalRange, self::single("a@[IPv6:$ip]", $smtp)->invalidReasonCode, $ip);
        }
        foreach (['100.128.0.1', '172.32.0.1', '8.8.8.8', 'IPv6:2606:4700::1', 'ipv6:2606:4700::1', 'IPv6:2001:200::1'] as $ip) {
            $this->assertFalse(self::single("a@[$ip]", $smtp)->invalid, $ip);
        }
        // RFC 5321 §4.1.3: one tag, at the start.
        foreach (['IPv6:IPv6:2607:f8b0::1', 'IPv6:2606:IPv6:4700::1111'] as $ip) {
            $this->assertSame(ParseErrorCode::InvalidIpAddress, self::single("a@[$ip]", $smtp)->invalidReasonCode, $ip);
        }
    }

    /** RFC 5322 §4.4 obs-domain-list: atext, literals and comments, nothing else. */
    public function testSourceRouteContent(): void
    {
        foreach (["<@h\x01:a@b.co>", "<@(\x01)h:a@b.co>", "<@h(\r\nX):a@b.co>", "<@h\r\nx:a@b.co>", '<@h(x:a@b.co>', '<@[1:a@b.co>'] as $in) {
            $this->assertTrue(self::single($in)->invalid, (string) json_encode($in));
        }
        foreach (['<@[IPv6:2001:db8::1]:u@h.com>', '<@a.com(x:y):u@h.com>', '<@a.com(x(>:\):)y):u@h.com>', '<@a(c).b:u@h.com>', "<@a(\u{e9}):u@h.com>"] as $in) {
            $this->assertSame('u@h.com', self::single($in)->simpleAddress, $in);
        }
        $this->assertSame(['u@h.com'], self::valid("<@a,\r\n @b:u@h.com>"));
        $this->assertTrue(self::single("<@\u{e9}:a@b.co>", ParseOptions::rfc5322()->withAllowUtf8Domain(false))->invalid);
        $this->assertFalse(self::single("<@\u{e9}:a@b.co>", ParseOptions::rfc5322()->withAllowUtf8Domain(true))->invalid);
    }

    public function testBlankQuotedNameStillNeedsAngleBrackets(): void
    {
        foreach (['" " a@b.com', '"" a@b.com', '"x" a@b.com'] as $in) {
            $this->assertSame(ParseErrorCode::NameWithoutAngleAddr, self::single($in, ParseOptions::rfc5322())->invalidReasonCode, $in);
        }
    }

    public function testWordStructureOfLocalPart(): void
    {
        $this->assertSame('a.b@a.co', self::single('a.(c)b@a.co')->simpleAddress);
        $this->assertSame(ParseErrorCode::AtextAfterComment, self::single('a(c)b@a.co')->invalidReasonCode);
        foreach (['"".a@a.co' => '".a"@a.co', '<"".a@a.co>' => '".a"@a.co', 'a.""@a.co' => '"a."@a.co', '<a.""@a.co>' => '"a."@a.co'] as $in => $simple) {
            $this->assertSame($simple, self::single($in)->simpleAddress, $in);
        }
        $this->assertSame('"."@a.co', self::single('"".""@a.co', ParseOptions::rfc2822())->simpleAddress);
        $this->assertSame(ParseErrorCode::ObsLocalPartNotAllowed, self::single('"".a@a.co', ParseOptions::rfc5321())->invalidReasonCode);
        foreach (['"John"Doe@y.co', '"a""b"@y.co', '<"a"b@y.co>'] as $in) {
            $this->assertSame(ParseErrorCode::AtextAfterQuotedString, self::single($in)->invalidReasonCode, $in);
        }
    }

    public function testLeadingSlashRuleIgnoresNamesAndComments(): void
    {
        foreach (['/a@b.co', '(c) /a@b.co', '() /a@b.co', 'x </a@b.co>', '</a@b.co>', '"x" <|a@b.co>'] as $in) {
            $this->assertSame(ParseErrorCode::InvalidCharacterAtStart, self::single($in)->invalidReasonCode, $in);
        }
        $this->assertSame(ParseErrorCode::InvalidCharacterAtStart, self::single('x /a@b.co', new ParseOptions())->invalidReasonCode);
        $this->assertFalse(self::single('a /b <c@d.co>')->invalid);
    }

    public function testNormalizerCallbackIsIsolatedFromTheParse(): void
    {
        $seen = [];
        $o = ParseOptions::rfc5322()->withLocalPartNormalizer(static function (string $l) use (&$seen): string {
            $seen[] = $l;

            return $l;
        });
        self::single('a@b.com c@d.com', $o);
        $this->assertSame([], $seen);
        self::single('a@b.com c@d.com', $o->withAllowTextAfterAddress(true));
        $this->assertSame(['a'], $seen);

        // setOptions() called from the callback does not touch the running parse.
        $parser = null;
        $parser = new Parse(null, ParseOptions::rfc5322()->withLocalPartNormalizer(static function (string $l) use (&$parser): string {
            /** @var Parse $parser */
            $parser->setOptions(ParseOptions::rfc5322()->withAllowQuotedString(false));

            return $l;
        }));
        $this->assertTrue($parser->parseMultiple('"a b"@b.com, "c d"@d.com')->success);
        $this->assertTrue($parser->parseMultiple('"a b"@b.com')->emailAddresses[0]->invalid);

        // Nor does setOptions(): the rest of the list keeps the rules it started with.
        $input = "a@b.com, c@\u{0430}pple.com, \"\"@d.com, e@a\u{200D}b.com, f@bbbb.com";
        $results = [];
        foreach ([false, true] as $swap) {
            $parser = null;
            $o = ParseOptions::rfc6531()->withDetectConfusableDomain(true)->withLengthLimits(new LengthLimits(64, 254, 12))
                ->withLocalPartNormalizer(static function (string $l) use (&$parser, $swap): string {
                    if ($swap) {
                        /** @var Parse $parser */
                        $parser->setOptions(new ParseOptions([], [','], true, new LengthLimits(64, 254, 3)));
                    }

                    return $l;
                });
            $parser = new Parse(null, $o);
            $results[] = $parser->parseMultiple($input)->toArray();
            $this->assertSame($swap, $parser->parseSingle('""@d.com')->invalidReasonCode === null);
        }
        $this->assertSame($results[0], $results[1]);
    }

    public function testParseInsideCallbackRaisesItsOwnDeprecation(): void
    {
        $parser = null;
        $inner = false;
        $parser = new Parse(null, ParseOptions::rfc5322()->withLocalPartNormalizer(static function (string $l) use (&$parser, &$inner): string {
            if (!$inner) {
                $inner = true;
                /** @var Parse $parser */
                $parser->parse('z@y.co', false);
            }

            return $l;
        }));
        $notices = [];
        set_error_handler(static function (int $no, string $message) use (&$notices): bool {
            $notices[] = $message;

            return true;
        });

        try {
            $parser->parseSingle('a@b.co');
            $parser->parseSingle('a@b.co');
        } finally {
            restore_error_handler();
        }
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('Parse::parse() is deprecated', $notices[0]);
    }

    /** A run of spaces is scanned once, not once per space. */
    public function testLongWhitespaceRunsAreLinear(): void
    {
        $spaces = str_repeat(' ', 50000);
        $start = hrtime(true);
        $this->assertFalse(self::single("a$spaces<a@b.co>")->invalid);
        $this->assertFalse(self::single("<a@b.co$spaces>")->invalid);
        $this->assertSame(['a@b.co'], self::valid("a@b.co$spaces,"));
        // Quadratic scanning takes minutes here.
        $this->assertLessThan(20.0, (hrtime(true) - $start) / 1e9);
    }
}
