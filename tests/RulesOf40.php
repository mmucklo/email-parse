<?php

declare(strict_types=1);

namespace Email\Tests;

use Email\ParseOptions;

/** 4.0 applies the rules that 3.10 only warns about; setting them explicitly does so here too. */
final class RulesOf40
{
    public static function apply(ParseOptions $o): ParseOptions
    {
        return $o
            ->withAllowUtf8Domain($o->allowUtf8Domain)
            ->withRejectTrailingDot($o->rejectTrailingDot)
            ->withAllowNameWithoutAngleAddr($o->allowNameWithoutAngleAddr)
            ->withAllowObsLocalPart($o->allowObsLocalPart)
            ->withAllowTextAfterAddress($o->allowTextAfterAddress);
    }
}
