<?php

declare(strict_types=1);

namespace Email\Fuzz;

use Email\Parse;
use Email\ParsedEmailAddress;
use Email\ParseOptions;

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
        $this->parsers = array_map(static fn (ParseOptions $o): Parse => new Parse(null, $o), $this->presets);
    }

    /** @throws InvariantViolation */
    public function check(string $input): void
    {
        foreach ($this->parsers as $preset => $parser) {
            $this->checkPreset($preset, $parser, $input);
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
        if (self::legacyParse($parser, $input, false) !== $one->toArray()) {
            $fail('parse(single) != parseSingle()->toArray()');
        }
        if (self::legacyParse($parser, $input, true) !== $many->toArray()) {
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

        if ($one->invalid) {
            return;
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
     * parse() is deprecated; compare against it without letting its notice
     * reach the fuzzer's error handler.
     *
     * @return array<string, mixed>
     */
    private static function legacyParse(Parse $parser, string $input, bool $multiple): array
    {
        set_error_handler(static fn (int $no): bool => $no === E_USER_DEPRECATED);

        try {
            return $parser->parse($input, $multiple);
        } finally {
            restore_error_handler();
        }
    }

    /** Resolve RFC 5322 §3.2.1 quoted-pairs so raw and decoded forms compare equal. */
    private static function decode(string $s): string
    {
        return (string) preg_replace('/\\\\(.)/s', '$1', $s);
    }
}
