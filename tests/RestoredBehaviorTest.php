<?php

declare(strict_types=1);

namespace Email\Tests;

use Email\Parse;
use Email\ParseErrorCode;
use Email\ParseOptions;
use PHPUnit\Framework\TestCase;

/** What 3.9 accepted and 4.0 rejects, unless an option brings it back. */
class RestoredBehaviorTest extends TestCase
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
            ['user@münchen.de', 'user@münchen.de', 'AllowUtf8Domain', true, ParseErrorCode::Utf8NotAllowedInDomain, ['rfc5321', 'rfc5322', 'rfc2822']],
            ['user@example.com.', 'user@example.com', 'RejectTrailingDot', false, ParseErrorCode::TrailingDotNotAllowed, ['rfc5321', 'rfc5322', 'rfc6531']],
            ['John j@x.com', 'j@x.com', 'AllowNameWithoutAngleAddr', true, ParseErrorCode::NameWithoutAngleAddr, ['rfc5321', 'rfc5322', 'rfc6531']],
            ['"a".b@x.com', '"a.b"@x.com', 'AllowObsLocalPart', true, ParseErrorCode::ObsLocalPartNotAllowed, ['rfc5321', 'rfc6531']],
            ['a@b.com anything', 'a@b.com', 'AllowTextAfterAddress', true, ParseErrorCode::TextAfterAddress, array_keys($presets)],
        ];
        foreach ($rules as [$in, $simple, $option, $keep, $code, $names]) {
            foreach ($names as $name) {
                yield "$option, $name" => [$in, $presets[$name], $simple, $option, $keep, $code];
            }
        }
    }

    /** @dataProvider rules */
    public function testRejectedUnlessTheOptionAllowsIt(string $in, ParseOptions $o, string $simple, string $option, bool $keep, ParseErrorCode $code): void
    {
        $address = (new Parse(null, $o))->parseSingle($in);
        $this->assertSame([$code, '', $in], [$address->invalidReasonCode, $address->simpleAddress, $address->originalAddress]);

        $address = (new Parse(null, $o->{"with$option"}($keep)))->parseSingle($in);
        $this->assertSame([false, $simple], [$address->invalid, $address->simpleAddress]);
    }

    /** No option accepts these. */
    public function testMalformedInput(): void
    {
        foreach ([ParseOptions::rfc5321(), ParseOptions::rfc5322(), ParseOptions::rfc6531(), ParseOptions::rfc2822(), new ParseOptions()] as $o) {
            foreach (['a@x.com>', '<a@x.com', 'user@goo(x)gle.com', 'a"b"@x.com', "a@b.com\r\n", "a@b.com \nBcc: x", "a@b.com x\r\nBcc: x"] as $in) {
                $this->assertTrue((new Parse(null, $o->withAllowTextAfterAddress(true)))->parseSingle($in)->invalid, $in);
            }
        }
    }
}
