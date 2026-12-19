<?php

/**
 * Writes a `dovetail:check` console command for the official Laravel Rust and Laravel Go app
 * skeletons. The command loads every row of every published table through the generated models,
 * serializes each one back to JSON, checks the contract hash and calls the asset loaders.
 *
 * Usage: php checks.php <contract.json> <rust-out.rs> <go-out.go>
 */

spl_autoload_register(static function(string $class): void {
    $prefix = 'JustinHoltWeb\\Dovetail\\';
    if (str_starts_with($class, $prefix)) {
        require __DIR__ . '/../../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

use JustinHoltWeb\Dovetail\Contract\Contract;
use JustinHoltWeb\Dovetail\Contract\Kind;
use JustinHoltWeb\Dovetail\Generators\GoGenerator;
use JustinHoltWeb\Dovetail\Generators\RustGenerator;

[, $contractFile, $rustOut, $goOut] = $argv;
$contract = Contract::fromJson(file_get_contents($contractFile));

$rust = [];
$rust[] = 'use laravel::console::{Console, command};';
$rust[] = '';
$rust[] = 'use crate::models::dovetail;';
$rust[] = '';
$rust[] = '/// Load every published row through the Dovetail models.';
$rust[] = '#[command("dovetail:check")]';
$rust[] = 'pub async fn dovetail_check(console: &mut Console) -> laravel::Result<()> {';
$rust[] = '    let current = dovetail::DovetailMeta::is_current().await?;';
$rust[] = '    console.line(format!("is_current {current}"));';
$rust[] = '    let mut total = 0usize;';
foreach ($contract->tableTypes() as $type) {
    $var = 'rows_' . strtolower(preg_replace('/[^A-Za-z0-9]/', '_', $type->name));
    $rust[] = "    let {$var} = dovetail::{$type->name}::all().await?;";
    $rust[] = "    for row in &{$var} {";
    $rust[] = '        let json = serde_json::to_string(row).expect("a published row serializes");';
    $rust[] = '        total += json.len();';
    $rust[] = '    }';
    $rust[] = "    console.line(format!(\"{$type->name} {}\", {$var}.len()));";
    foreach ($type->fields as $field) {
        if ($type->role === 'entry' && $field->kind === Kind::RELATION && $field->target === Kind::TARGET_ASSETS && $contract->assetType() !== null) {
            $rust[] = "    for row in &{$var} {";
            $rust[] = "        let assets = row.{$field->column}_assets().await?;";
            $rust[] = "        if assets.len() != row." . RustGenerator::modelIdent($field->column) . '.0.len() { console.line(format!("note: {} of {} assets published for element {}", assets.len(), row.' . RustGenerator::modelIdent($field->column) . '.0.len(), row.element_id)); }';
            $rust[] = '    }';
        }
    }
}
$rust[] = '    console.line(format!("json_bytes {total}"));';
$rust[] = '    Ok(())';
$rust[] = '}';
file_put_contents($rustOut, implode("\n", $rust) . "\n");

$go = [];
$go[] = 'package commands';
$go[] = '';
$go[] = 'import (';
$go[] = "\t\"context\"";
$go[] = "\t\"encoding/json\"";
$go[] = "\t\"fmt\"";
$go[] = '';
$go[] = "\t\"go.laravel.com/console\"";
$go[] = "\t\"go.laravel.com/model\"";
$go[] = '';
$go[] = "\t\"app/models/dovetail\"";
$go[] = ')';
$go[] = '';
$go[] = '// DovetailCheck loads every published row through the Dovetail models.';
$go[] = 'type DovetailCheck struct{}';
$go[] = '';
$go[] = 'func (*DovetailCheck) Name() string        { return "dovetail:check" }';
$go[] = 'func (*DovetailCheck) Description() string { return "Load every published row" }';
$go[] = '';
$go[] = 'func (*DovetailCheck) Run(ctx context.Context, c *console.Console) error {';
$go[] = "\tcurrent, err := dovetail.IsCurrent(ctx)";
$go[] = "\tif err != nil {";
$go[] = "\t\treturn err";
$go[] = "\t}";
$go[] = "\tc.Line(fmt.Sprintf(\"is_current %v\", current))";
$go[] = "\ttotal := 0";
foreach ($contract->tableTypes() as $type) {
    $go[] = "\t{";
    $go[] = "\t\trows, err := model.Query[dovetail.{$type->name}]().Get(ctx)";
    $go[] = "\t\tif err != nil {";
    $go[] = "\t\t\treturn fmt.Errorf(\"{$type->name}: %w\", err)";
    $go[] = "\t\t}";
    $go[] = "\t\tfor _, row := range rows {";
    $go[] = "\t\t\tb, err := json.Marshal(row)";
    $go[] = "\t\t\tif err != nil {";
    $go[] = "\t\t\t\treturn err";
    $go[] = "\t\t\t}";
    $go[] = "\t\t\ttotal += len(b)";
    foreach ($type->fields as $field) {
        if ($type->role === 'entry' && $field->kind === Kind::RELATION && $field->target === Kind::TARGET_ASSETS && $contract->assetType() !== null) {
            $name = GoGenerator::goName($field->column);
            $go[] = "\t\t\tif _, err := row.{$name}Assets(ctx); err != nil {";
            $go[] = "\t\t\t\treturn err";
            $go[] = "\t\t\t}";
        }
    }
    $go[] = "\t\t}";
    $go[] = "\t\tc.Line(fmt.Sprintf(\"{$type->name} %d\", len(rows)))";
    $go[] = "\t}";
}
$go[] = "\tc.Line(fmt.Sprintf(\"json_bytes %d\", total))";
$go[] = '';
$go[] = "\treturn nil";
$go[] = '}';
file_put_contents($goOut, implode("\n", $go) . "\n");
echo "wrote checks\n";
