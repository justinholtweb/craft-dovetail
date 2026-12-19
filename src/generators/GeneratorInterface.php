<?php

namespace justinholtweb\dovetail\generators;

use justinholtweb\dovetail\contract\Contract;

/**
 * Turns a contract into source code for one language.
 *
 * Generators are pure: they see only the contract and their options, never Craft, so the same
 * contract always produces the same file and the unit tests can check it byte for byte.
 */
interface GeneratorInterface
{
    /** The handle used on the command line and in URLs, such as `rust`. */
    public static function handle(): string;

    public static function displayName(): string;

    /** The file name the generated source is offered under, such as `dovetail.rs`. */
    public function fileName(): string;

    public function generate(Contract $contract): string;
}
