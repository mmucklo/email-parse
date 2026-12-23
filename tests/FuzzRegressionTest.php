<?php

declare(strict_types=1);

namespace Email\Tests;

use Email\Fuzz\ParseInvariants;
use PHPUnit\Framework\TestCase;

/**
 * Replays the fuzzing seeds and every saved fuzzer finding through the same
 * invariants the fuzz target enforces (see fuzz/parse-target.php).
 */
class FuzzRegressionTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function inputs(): iterable
    {
        foreach (['seeds', 'regressions'] as $dir) {
            foreach (glob(__DIR__ . "/../fuzz/$dir/*") ?: [] as $file) {
                yield "$dir/" . basename($file) => [(string) file_get_contents($file)];
            }
        }
    }

    /** @dataProvider inputs */
    public function testInvariantsHold(string $input): void
    {
        (new ParseInvariants())->check($input);
        $this->addToAssertionCount(1);
    }
}
