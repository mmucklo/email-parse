<?php

declare(strict_types=1);

namespace Email\Tests;

use Email\Parse;
use Email\ParsedEmailAddress;
use Email\ParseErrorCode;
use Email\ParseOptions;
use PHPUnit\Framework\TestCase;

/** What 3.9 accepted and 4.0 rejects: 3.10 accepts it with a notice, unless the option was set. */
class DeferredRulesTest extends TestCase
{
    /** @return iterable<string, array{string, ParseOptions, string, string, bool, ParseErrorCode}> */
    public static function rules(): iterable
    {
        $presets = [
            'legacy' => new ParseOptions(), 'rfc5321' => ParseOptions::rfc5321(), 'rfc5322' => ParseOptions::rfc5322(),
            'rfc6531' => ParseOptions::rfc6531(), 'rfc2822' => ParseOptions::rfc2822(),
        ];
        // input, simple address, builder, the value that keeps accepting it, error code, presets
        $rules = [
            ['user@münchen.de', 'user@münchen.de', 'AllowUtf8Domain', true, ParseErrorCode::Utf8NotAllowedInDomain(), ['rfc5321', 'rfc5322', 'rfc2822']],
            ['user@example.com.', 'user@example.com', 'RejectTrailingDot', false, ParseErrorCode::TrailingDotNotAllowed(), ['rfc5321', 'rfc5322', 'rfc6531']],
            ['John j@x.com', 'j@x.com', 'AllowNameWithoutAngleAddr', true, ParseErrorCode::NameWithoutAngleAddr(), ['rfc5321', 'rfc5322', 'rfc6531']],
            ['"a".b@x.com', '"a.b"@x.com', 'AllowObsLocalPart', true, ParseErrorCode::ObsLocalPartNotAllowed(), ['rfc5321', 'rfc6531']],
            ['a@b.com anything', 'a@b.com', 'AllowTextAfterAddress', true, ParseErrorCode::TextAfterAddress(), array_keys($presets)],
        ];
        foreach ($rules as [$in, $simple, $option, $keep, $code, $names]) {
            foreach ($names as $name) {
                yield "$option, $name" => [$in, $presets[$name], $simple, $option, $keep, $code];
            }
        }
    }

    /** @dataProvider rules */
    public function testAcceptedWithANoticeUntilTheOptionIsSet(string $in, ParseOptions $o, string $simple, string $option, bool $keep, ParseErrorCode $code): void
    {
        [$address, $notices] = self::parse($in, $o);
        $this->assertSame([false, $simple], [$address->invalid, $address->simpleAddress]);
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('4.0 rejects it', $notices[0]);
        $value = $keep ? 'true' : 'false';
        $this->assertStringContainsString("with$option($value) to keep", $notices[0]);

        [$address, $notices] = self::parse($in, $o->{"with$option"}($keep));
        $this->assertSame([false, $simple, []], [$address->invalid, $address->simpleAddress, $notices]);

        [$address, $notices] = self::parse($in, $o->{"with$option"}(!$keep));
        $this->assertSame([$code, []], [$address->invalidReasonCode, $notices]);
    }

    /** @dataProvider rules */
    public function testAnotherOptionKeepsTheRuleDeferred(string $in, ParseOptions $o, string $simple): void
    {
        [$address, $notices] = self::parse($in, $o->withBannedChars(['%'])->withDetectConfusableDomain(true));
        $this->assertSame($simple, $address->simpleAddress);
        $this->assertCount(1, $notices);
    }

    public function testConstructorValuesAreExplicit(): void
    {
        foreach ([
            ['a@münchen.de', self::options(['allowUtf8Domain' => false]), ParseErrorCode::Utf8NotAllowedInDomain()],
            ['a@b.com.', self::options(['rejectTrailingDot' => true]), ParseErrorCode::TrailingDotNotAllowed()],
            ['J a@b.com', self::options(['allowNameWithoutAngleAddr' => false]), ParseErrorCode::NameWithoutAngleAddr()],
            ['"a".b@b.com', self::options(['validateQuotedContent' => true, 'allowObsLocalPart' => false]), ParseErrorCode::ObsLocalPartNotAllowed()],
            ['a@b.com x', self::options(['allowTextAfterAddress' => false]), ParseErrorCode::TextAfterAddress()],
            ['"a".b@b.com', self::options(['validateQuotedContent' => true, 'allowObsLocalPart' => true]), null],
            ['a@b.com x', self::options(['allowTextAfterAddress' => true]), null],
        ] as [$in, $o, $code]) {
            [$address, $notices] = self::parse($in, $o);
            $this->assertSame([$code, []], [$address->invalidReasonCode, $notices], $in);
        }
        $this->assertCount(1, self::parse('"a".b@b.com', self::options(['validateQuotedContent' => true]))[1]);
    }

    public function testOneNoticePerRuleAndParse(): void
    {
        $notices = self::notices(static function (): void {
            $r = (new Parse(null, ParseOptions::rfc5322()))->parseMultiple('a@b.com., c@d.com., J e@münchen.de, k@y.com');
            self::assertSame([true, 4], [$r->success, count($r->emailAddresses)]);
        });
        $this->assertCount(3, $notices);
        $this->assertCount(2, self::notices(static function (): void {
            iterator_to_array((new Parse(null, ParseOptions::rfc5322()))->parseStream(['a@b.com.', 'c@d.com.', 'e@f.com']));
        }));
    }

    public function testNoNoticeForValidOrRejectedAddresses(): void
    {
        foreach ([ParseOptions::rfc5321(), ParseOptions::rfc5322(), ParseOptions::rfc6531(), ParseOptions::rfc2822(), new ParseOptions()] as $o) {
            foreach (['a@b.com', 'a@b.com ', 'a@b.com (c)', 'J <a@b.com>', '"J. D" <a@b.com>', '"a.b"@b.com', 'J a@@münchen.de. x', '"a".b@-x.com. y'] as $in) {
                $this->assertSame([], self::parse($in, $o)[1], $in);
            }
        }
    }

    /** A source route is a domain list, so the same rule applies to it. */
    public function testInternationalSourceRoute(): void
    {
        [$address, $notices] = self::parse('<@münchen.de:a@b.com>', ParseOptions::rfc5322());
        $this->assertSame('a@b.com', $address->simpleAddress);
        $this->assertCount(1, $notices);
    }

    /** What 3.10 refuses, whatever the options say. */
    public function testMalformedInputIsNotDeferred(): void
    {
        foreach ([ParseOptions::rfc5321(), ParseOptions::rfc5322(), ParseOptions::rfc6531(), ParseOptions::rfc2822(), new ParseOptions()] as $o) {
            foreach (['a@x.com>', '<a@x.com', 'user@goo(x)gle.com', 'a"b"@x.com', "a@b.com\r\n", "a@b.com \nBcc: x", "a@b.com x\r\nBcc: x"] as $in) {
                [$address, $notices] = self::parse($in, $o->withAllowTextAfterAddress(true));
                $this->assertSame([true, []], [$address->invalid, $notices], $in);
            }
        }
    }

    /** @param array<string, bool> $values constructor arguments by name */
    private static function options(array $values): ParseOptions
    {
        $args = [];
        foreach ((new \ReflectionMethod(ParseOptions::class, '__construct'))->getParameters() as $p) {
            $args[] = array_key_exists($p->getName(), $values) ? $values[$p->getName()] : $p->getDefaultValue();
        }

        return new ParseOptions(...$args);
    }

    /** @return array{ParsedEmailAddress, list<string>} */
    private static function parse(string $in, ParseOptions $o): array
    {
        $address = null;
        $notices = self::notices(static function () use ($in, $o, &$address): void {
            $address = (new Parse(null, $o))->parseSingle($in);
        });
        self::assertInstanceOf(ParsedEmailAddress::class, $address);

        return [$address, $notices];
    }

    /** @return list<string> */
    private static function notices(callable $fn): array
    {
        $seen = [];
        set_error_handler(static function (int $no, string $message) use (&$seen): bool {
            $seen[] = $message;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $fn();
        } finally {
            restore_error_handler();
        }

        return $seen;
    }
}
