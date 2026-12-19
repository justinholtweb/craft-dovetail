# Extending Dovetail

## Publishing your own field type as a known kind

By default, a field type Dovetail doesn't recognise is published as `json`: its
`serializeValue()` output, typed as `serde_json::Value` in Rust and as `json.RawMessage` in Go.
If your field holds something simpler, map it to a kind. Dovetail will then store it in a typed
column and generate a typed field:

```php
use justinholtweb\dovetail\contract\Kind;
use justinholtweb\dovetail\events\RegisterFieldKindsEvent;
use justinholtweb\dovetail\services\ContractBuilder;
use yii\base\Event;

Event::on(ContractBuilder::class, ContractBuilder::EVENT_REGISTER_FIELD_KINDS, function(RegisterFieldKindsEvent $event) {
    $event->kinds[\my\plugin\fields\StarRating::class] = Kind::INTEGER;
});
```

The value is then read in the same way as a built-in field of that kind. An `integer` field, for
example, is read with `is_numeric()` and then rounded. Available kinds are listed in
`src/contract/Kind.php`. Changing a field's kind is a breaking change to the contract.

## Adding a language

Generators are pure functions from a contract to a source file. Implement
`justinholtweb\dovetail\generators\GeneratorInterface` and register the class:

```php
use justinholtweb\dovetail\events\RegisterGeneratorsEvent;
use justinholtweb\dovetail\services\Generators;

Event::on(Generators::class, Generators::EVENT_REGISTER_GENERATORS, function(RegisterGeneratorsEvent $event) {
    $event->generators[] = \my\plugin\TypeScriptGenerator::class;
});
```

It appears on the Code screen and works with `php craft dovetail/generate <handle>`. Read the
contract through `Contract::tableTypes()`, `blockTypes()` and `TableSchema::columns()`, and see the
Rust and Go generators for how the base columns, block unions and JSON keys are laid out.
