<?php

declare(strict_types=1);

namespace Email\Fuzz;

use Email\Parse;
use Email\ParsedEmailAddress;
use Email\ParseOptions;
use Email\ParseResult;

/**
 * Properties every input must satisfy under every preset. Shared by the
 * php-fuzzer target (fuzz/parse-target.php) and FuzzRegressionTest, so an
 * input the fuzzer finds becomes a permanent test once saved to
 * fuzz/regressions/.
 */
final class ParseInvariants
{
    /** @var array<string, ParseOptions> */
    private array $presets;

    /** @var array<string, Parse> */
    private array $parsers;

    public function __construct()
    {
        $this->presets = [
            'legacy' => new ParseOptions(),
            'rfc5321' => ParseOptions::rfc5321(),
            'rfc5322' => ParseOptions::rfc5322(),
            'rfc6531' => ParseOptions::rfc6531(),
            'rfc2822' => ParseOptions::rfc2822(),
        ];
        foreach (['legacy', 'rfc5322', 'rfc6531'] as $preset) {
            $this->presets["$preset, comma only"] = $this->presets[$preset]->withUseWhitespaceAsSeparator(false);
        }
        // The rules that 4.0 applies and 3.10 only warns about.
        foreach (['rfc5321', 'rfc5322'] as $preset) {
            $this->presets["$preset, as in 4.0"] = $this->presets[$preset]->withAllowUtf8Domain(false)->withRejectTrailingDot(true)
                ->withAllowNameWithoutAngleAddr(false)->withAllowObsLocalPart(false)->withAllowTextAfterAddress(false);
        }
        foreach ([' ', ''] as $replacement) {
            $this->presets["rfc5322, line break to '$replacement'"] = $this->presets['rfc5322']->withLineBreakReplacement($replacement);
            $this->presets["comma only, line break to '$replacement'"] = $this->presets['rfc5322, comma only']->withLineBreakReplacement($replacement);
        }
        $this->parsers = array_map(static fn (ParseOptions $o): Parse => new Parse(null, $o), $this->presets);
    }

    /** @throws InvariantViolation */
    public function check(string $input): void
    {
        // Deprecation notices are expected; anything else is a finding.
        set_error_handler(static fn (int $no): bool => $no === E_USER_DEPRECATED);

        try {
            foreach ($this->parsers as $preset => $parser) {
                $this->checkPreset($preset, $parser, $input);
            }
        } finally {
            restore_error_handler();
        }
    }

    private function checkPreset(string $preset, Parse $parser, string $input): void
    {
        $fail = static function (string $what, string $detail = '') use ($preset, $input): never {
            throw new InvariantViolation(sprintf('[%s] %s for %s%s', $preset, $what, json_encode($input, JSON_INVALID_UTF8_SUBSTITUTE), $detail === '' ? '' : ': ' . $detail));
        };

        $one = $parser->parseSingle($input);
        $many = $parser->parseMultiple($input);

        // The array API, typed API and stream describe the same parse.
        if ($parser->parse($input, false) !== $one->toArray()) {
            $fail('parse(single) != parseSingle()->toArray()');
        }
        if ($parser->parse($input, true) !== $many->toArray()) {
            $fail('parse(multiple) != parseMultiple()->toArray()');
        }
        $streamed = array_map(
            static fn (ParsedEmailAddress $a): array => $a->toArray(),
            iterator_to_array($parser->parseStream([$input]), false)
        );
        if ($streamed !== $many->toArray()['email_addresses']) {
            $fail('parseStream() != parseMultiple()');
        }

        // A reused parser carries no state between parses.
        if ((new Parse(null, $this->presets[$preset]))->parseSingle($input)->toArray() !== $one->toArray()) {
            $fail('reused parser differs from a fresh one');
        }

        $this->checkList($parser, $input, $many, $fail);

        if ($one->invalid) {
            return;
        }

        // `address` and canonical() keep the mailbox and the display name.
        $name = self::decode($one->nameParsed);
        foreach (['address' => $one->address, 'canonical()' => $one->canonical()] as $what => $form) {
            $list = $parser->parseMultiple($form)->emailAddresses;
            if (count($list) !== 1 || $list[0]->invalid) {
                $fail("$what is not one valid address", $form);
            }
            if ($list[0]->domainPart !== $one->domainPart || self::decode($list[0]->localPartParsed) !== self::decode($one->localPartParsed)) {
                $fail("$what names another mailbox", $form);
            }
            // A bare backslash outside quotes is literal, so only quoted names decode.
            if (($one->name[0] ?? '') === '"' && self::decode($list[0]->nameParsed) !== $name) {
                $fail("$what changes the display name", $form);
            }
            if (strpbrk($form, "\r\n") !== false) {
                $fail("$what has a line break", $form);
            }
        }

        // simpleAddress is a fixed point.
        $again = $parser->parseSingle($one->simpleAddress);
        if ($again->invalid || $again->simpleAddress !== $one->simpleAddress) {
            $fail('simpleAddress is not a fixed point', $one->simpleAddress . ' -> ' . ($again->invalidReasonCode->value ?? $again->simpleAddress));
        }

        // canonical() re-parses to the same mailbox and is idempotent.
        $canonical = $one->canonical();
        $reparsed = $parser->parseSingle($canonical);
        if ($reparsed->invalid) {
            $fail('canonical() does not re-parse', $canonical . ' (' . ($reparsed->invalidReasonCode->value ?? '') . ')');
        }
        if (self::decode($reparsed->localPartParsed) !== self::decode($one->localPartParsed) || $reparsed->domainPart !== $one->domainPart) {
            $fail('canonical() changes the mailbox', $canonical);
        }
        if ($reparsed->canonical() !== $canonical) {
            $fail('canonical() is not idempotent', $canonical . ' -> ' . $reparsed->canonical());
        }

        // RFC 5321 §4.5.3.1.1 / §4.5.3.1.3 octet limits.
        if ($preset === 'rfc5321' && (strlen(self::decode($one->localPartParsed)) > 64 || strlen($one->simpleAddress) > 254)) {
            $fail('RFC 5321 length limit exceeded', $one->simpleAddress);
        }
    }

    /**
     * List properties: success means at least one address and no invalid one, every
     * original address is text of the input (unless line breaks are patched), and an
     * address before or after the input is found whatever the input holds.
     *
     * @param callable(string, string=): never $fail
     */
    private function checkList(Parse $parser, string $input, ParseResult $many, callable $fail): void
    {
        $invalid = 0;
        $patched = $parser->getOptions()->lineBreakReplacement !== null;
        foreach ($many->emailAddresses as $a) {
            $invalid += (int) $a->invalid;
            if (!$patched && !str_contains($input, $a->originalAddress)) {
                $fail('original_address is not in the input', $a->originalAddress);
            }
        }
        if ($many->success !== ($invalid === 0 && $many->emailAddresses !== [])) {
            $fail('success does not match the entries');
        }

        $before = $parser->parseMultiple('s@t.co,' . $input)->emailAddresses;
        if (($before[0]->address ?? '') !== 's@t.co' || self::arrays(array_slice($before, 1)) !== self::arrays($many->emailAddresses)) {
            $fail('an address before the input changes the result');
        }
        // An open comment, literal or route may take the rest of the list.
        if (strpbrk($input, '([<') === false) {
            $after = $parser->parseMultiple($input . ',u@v.co')->emailAddresses;
            if ($after === [] || $after[count($after) - 1]->address !== 'u@v.co') {
                $fail('an address after the input is lost');
            }
        }
    }

    /**
     * @param array<int, ParsedEmailAddress> $addresses
     * @return array<int, array<string, mixed>>
     */
    private static function arrays(array $addresses): array
    {
        return array_map(static fn (ParsedEmailAddress $a): array => $a->toArray(), array_values($addresses));
    }

    /** Resolve RFC 5322 §3.2.1 quoted-pairs so raw and decoded forms compare equal. */
    private static function decode(string $s): string
    {
        return (string) preg_replace('/\\\\(.)/s', '$1', $s);
    }
}
