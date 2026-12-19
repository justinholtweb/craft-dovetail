# Upgrading from Dovetail 5 to Dovetail 6

> Dovetail 6 is for **Craft CMS 6, which is still in beta**. Use caution on production sites.

Dovetail 6 is a native Craft 6 plugin. It needs Craft 6 and PHP 8.5, and has no
`craftcms/yii2-adapter` dependency.

## Before you start

Be on any Dovetail 5 release (5.0.0-beta.1 or later). Dovetail 6 refuses to install over anything
older (`$minVersionRequired`).

## Upgrade

1. Upgrade Craft to 6 following Craft's own guide.
2. Require Dovetail 6:

   ```sh
   composer require justinholtweb/craft-dovetail:^6.0.0-beta.1
   php artisan craft:up
   ```

There is no data migration: Dovetail 6 uses the same tables with the same columns.

## What carries over

- **The published contract and its history** (`dovetail_contracts`), unchanged.
- **The published tables** (`dovetail_<section>_<type>`, `dovetail_assets`) and `dovetail_meta`.
  Their columns are the same, so code you generated on Craft 5 keeps reading them, and
  `DovetailMeta::is_current()` / `dovetail.IsCurrent()` still answer true.
- **Settings** (project config, same keys). `config/dovetail.php` overrides move to
  `config/craft/dovetail.php`, with the same keys.
- **Generated code.** The generators are identical, so the same contract produces byte-identical
  Rust and Go on both versions.

## After upgrading

Run `php artisan dovetail:contract`. Most sites show no changes. These do show up:

- **Categories and tags.** Craft 6 has no categories or tags; if your Craft 5 contract related to
  them, the upgrade converts them to entries and the fields' relation targets change. Republish
  and regenerate.
- **Markdown fields** (new in Craft 6) publish as `richText`, rendered to HTML.

Then run `php artisan dovetail:sync` once to refill every row on Craft 6.

## What changed

| Dovetail 5 | Dovetail 6 |
| --- | --- |
| Namespace `justinholtweb\dovetail\…` | `JustinHoltWeb\Dovetail\…` (`contract` → `Contract`, `generators` → `Generators`) |
| `php craft dovetail/contract/publish` | `php artisan dovetail:contract:publish` (the old name still works through `php craft`). Likewise `dovetail:contract`, `dovetail:contract:export`, `dovetail:generate`, `dovetail:sync`, `dovetail:sync:element` |
| `Event::on(ContractBuilder::class, ContractBuilder::EVENT_REGISTER_FIELD_KINDS, …)` | `Event::listen(fn (\JustinHoltWeb\Dovetail\Events\RegisterFieldKinds $e) => …)`, same `$e->kinds` |
| `Event::on(Generators::class, Generators::EVENT_REGISTER_GENERATORS, …)` | `Event::listen(fn (\JustinHoltWeb\Dovetail\Events\RegisterGenerators $e) => …)`, same `$e->generators` |
| `Plugin::getInstance()->publisher` etc. | `app(\JustinHoltWeb\Dovetail\Services\Publisher::class)` etc. |
| **Dovetail → Settings** | **Settings → Plugins → Dovetail** |
| Craft's queue (`php craft queue/listen`) | Laravel's queue (`php artisan queue:work`) |
