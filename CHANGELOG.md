# Release Notes for Dovetail

## 6.0.0-beta.1 - 2026-12-19

> {warning} Dovetail 6 is for Craft CMS 6, which is still in beta. Use caution on production sites.
> Upgrading from Dovetail 5? See [UPGRADING.md](https://github.com/justinholtweb/craft-dovetail/blob/6.0.0/UPGRADING.md).

### Added

- Craft CMS 6 support, as a native Laravel plugin (no `craftcms/yii2-adapter`). Everything in
  5.0.0-beta.1 carries over: the contract, read-only tables and JSON, the Laravel Rust and Laravel
  Go generators, the Contract, Code and History screens, and the console commands (now Artisan
  commands, with Dovetail 5's names still working through `php craft`).
- Markdown fields publish as `richText`, rendered to HTML.

### Changed

- Settings live under Settings → Plugins → Dovetail.
- Categories and Tags relation targets are gone, along with Craft 6's categories and tags.

## 5.0.0-beta.1 - 2026-12-19

### Added

- The content contract: a typed snapshot of your sections, entry types and field layouts. It is
  published explicitly, with changes graded breaking, additive or cosmetic, and every publish is
  kept in History.
- Read-only tables in Craft's database: one per section and entry type, plus one for assets. They
  are kept current as entries and assets are saved, moved and deleted. When the contract is
  republished, only the tables whose shape changed are rebuilt.
- JSON publishing, as an alternative to the tables or alongside them.
- Laravel Rust models (`laravel-rust` 0.4): Matrix fields become tagged enums, plus asset loaders
  and a contract-hash check. This is the recommended target.
- Laravel Go models (`go.laravel.com` v0.4): Matrix fields become unions, plus the same loaders and
  check.
- Console commands for status, publishing, export, code generation with a `--check` mode for CI,
  and refills.
- Events for mapping third-party field types to a kind and for adding generators.
