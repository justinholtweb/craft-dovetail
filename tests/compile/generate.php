<?php

/**
 * Writes the Rust and Go generated from tests/fixtures/contract.php into the compile projects.
 * Run by tests/compile/run.sh; needs nothing but PHP (no Craft, no Composer).
 */

spl_autoload_register(static function(string $class): void {
    $prefix = 'justinholtweb\\dovetail\\';
    if (str_starts_with($class, $prefix)) {
        require __DIR__ . '/../../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

$contract = require __DIR__ . '/../fixtures/contract.php';

file_put_contents(__DIR__ . '/rust/src/models/dovetail.rs', (new justinholtweb\dovetail\generators\RustGenerator())->generate($contract));
file_put_contents(__DIR__ . '/go/dovetail/dovetail.go', (new justinholtweb\dovetail\generators\GoGenerator())->generate($contract));
echo "generated\n";
