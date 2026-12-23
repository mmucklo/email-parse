<?php

declare(strict_types=1);

/*
 * php-fuzzer target: every input must satisfy ParseInvariants under every
 * preset. An exception, PHP warning or invariant violation is a crash.
 *
 *   composer fuzz
 *
 * Save a crashing input to fuzz/regressions/ so FuzzRegressionTest replays it.
 */

use Email\Fuzz\ParseInvariants;

require __DIR__ . '/../vendor/autoload.php';

$invariants = new ParseInvariants();

/** @var PhpFuzzer\Config $config Provided by php-fuzzer. */
$config->setTarget(static function (string $input) use ($invariants): void {
    $invariants->check($input);
});
// RFC 5321 §4.5.3.1.3: 256-octet path; leave room for display names and lists.
$config->setMaxLen(512);
