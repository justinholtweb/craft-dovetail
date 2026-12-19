# Extending Dovetail (Craft 6)

> This is Dovetail 6, for Craft CMS 6, which is still in beta. Use caution on production sites.

## Publishing your own field type as a known kind

By default, a field type Dovetail doesn't recognise is published as `json`: its
`serializeValue()` output, typed as `serde_json::Value` in Rust and as `json.RawMessage` in Go.
If your field holds something simpler, map it to a kind. Dovetail will then store it in a typed
column and generate a typed field:

```php
use Illuminate\Support\Facades\Event;
use JustinHoltWeb\Dovetail\Contract\Kind;
use JustinHoltWeb\Dovetail\Events\RegisterFieldKinds;

Event::listen(function (RegisterFieldKinds $event) {
    $event->kinds[\My\Plugin\Fields\StarRating::class] = Kind::INTEGER;
});
```

The value is then read in the same way as a built-in field of that kind. An `integer` field, for
example, is read with `is_numeric()` and then rounded. Available kinds are listed in
`src/Contract/Kind.php`. Changing a field's kind is a breaking change to the contract.

## Adding a language

Generators are pure functions from a contract to a source file. Implement
`JustinHoltWeb\Dovetail\Generators\GeneratorInterface` and register the class:

```php
use Illuminate\Support\Facades\Event;
use JustinHoltWeb\Dovetail\Events\RegisterGenerators;

Event::listen(function (RegisterGenerators $event) {
    $event->generators[] = \My\Plugin\TypeScriptGenerator::class;
});
```

It appears on the Code screen and works with `php artisan dovetail:generate <handle>`. Read the
contract through `Contract::tableTypes()`, `blockTypes()` and `TableSchema::columns()`, and see the
Rust and Go generators for how the base columns, block unions and JSON keys are laid out.

## Services

Everything is in the container: `app(\JustinHoltWeb\Dovetail\Services\Contracts::class)` for the
published contract and its draft, `Publisher` to publish or refill, `Sync` to re-project elements,
`Generators` for code. The contract, differ and generators (`src/Contract`, `src/Generators`) are
identical to Dovetail 5's apart from namespaces.
