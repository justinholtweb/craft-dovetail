# Dovetail

**A typed content contract for Craft CMS 6. Generate Laravel Rust and Laravel Go models from your
sections, entry types and field layouts, and read the content through read-only tables or JSON.**

> [!WARNING]
> This is Dovetail 6, for **Craft CMS 6, which is still in beta**. Craft 6's APIs can change
> between betas, and so can this plugin's. **Use caution on production sites.** For Craft 5, use
> Dovetail 5 (the `main` branch).

Edit in Craft, serve from Rust. Dovetail turns your content model into a contract, publishes every
entry into plain, typed, read-only tables (one per section and entry type, plus one for assets), and
generates the models that read them: `#[model]` structs for
[Laravel Rust](https://laravel.com/rust) (recommended) or `model.Model` structs for
[Laravel Go](https://laravel.com/go). Matrix fields become tagged enums. Dates, money, links and
relations arrive as real types, not strings to parse.

```rust
use crate::models::dovetail::{BlogArticle, BlogArticleBody};

let posts = BlogArticle::query()
    .filter(BlogArticle::site.eq("default") & BlogArticle::status.eq("live"))
    .order_by(BlogArticle::post_date.desc())
    .get()
    .await?;

for block in posts[0].body.iter() {
    match block {
        BlogArticleBody::Text(text) => println!("{:?}", text.copy),
        BlogArticleBody::Gallery(gallery) => println!("{} images", gallery.images.len()),
        BlogArticleBody::Unknown => {}
    }
}
```

Free to use under the [Craft License](LICENSE.md), like every plugin in this family. Note that free
does not mean MIT.

---

## Why a contract

Laravel Rust and Laravel Go are separate frameworks, not bridges to PHP. They can't read Craft's
element tables, content JSON or caches, and they shouldn't. Dovetail gives them a surface that is
built for them: flat tables with one column per field, and a typed description of every column.

The **published contract is a lock file**. Code is generated from it, and the tables are written
from it. The live content model is never used directly. When someone adds a field in Craft,
Dovetail shows the change and grades it:

| Grade | Meaning | Example |
|---|---|---|
| **Additive** | Old code keeps working and doesn't see the new data | a new field, a new section |
| **Breaking** | Old code reads the wrong thing or stops compiling | a field removed or changed from text to number |
| **Cosmetic** | Only doc comments change | a label or instructions |

Nothing changes in the tables until the contract is published again. Publishing rebuilds only the
tables whose shape changed, and records the contract in History. Generated code carries the
contract's hash, and `DovetailMeta::is_current()` (Rust) or `dovetail.IsCurrent(ctx)` (Go) tells
a running app whether it was built against the contract the database holds.

## Requirements

Craft CMS 6.0.0-beta.1 or later (beta) and PHP 8.5+. Dovetail 6 is a native Laravel plugin: it
doesn't need `craftcms/yii2-adapter`. Generated code targets `laravel-rust` 0.4 (Rust 1.99+) and
`go.laravel.com` v0.4 (Go 1.27+). Both frameworks are in beta.

## Installation

```sh
composer require justinholtweb/craft-dovetail:^6.0.0-beta.1
php artisan craft:plugin:install dovetail
```

## Getting started

1. **Publish.** Go to **Dovetail → Contract** and click **Publish contract**, or run
   `php artisan dovetail:contract:publish`. Dovetail creates `dovetail_<section>_<entry type>`
   for each entry type and `dovetail_assets`, then fills them.
2. **Generate.** Go to **Dovetail → Code** and download `dovetail.rs`, or run:
   ```sh
   php artisan dovetail:generate rust --output=../site-rs/src/models/dovetail.rs
   php artisan dovetail:generate go --output=../site-go/models/dovetail/dovetail.go
   ```
3. **Wire it up (Rust).** Add `pub mod dovetail;` to `src/models/mod.rs`, then add these
   dependencies:
   ```toml
   laravel-rust = { version = "0.4", features = ["database-mysql"] }
   serde = { version = "1", features = ["derive"] }
   serde_json = "1"
   ```
   Point `DATABASE_URL` at Craft's database (`mysql://db:…@host/craft`). Dovetail has been
   verified end to end on MySQL. PostgreSQL goes through the same schema builder but hasn't been
   tested yet.
4. **Keep it current.** Saves, moves and deletes reach the tables through Laravel's queue
   (`php artisan queue:work`). After a deploy that changes the content model, run
   `php artisan dovetail:contract:publish --yes` and ship the regenerated code with it.

### A read-only database user

The tables are for reading. Give the Rust or Go app a user that can do nothing else:

```sql
CREATE USER 'site_rs'@'%' IDENTIFIED BY '…';
GRANT SELECT ON craft.`craft_dovetail\_%` TO 'site_rs'@'%';
```

(MySQL; use your table prefix. On PostgreSQL, grant `SELECT` on the `dovetail_` tables.)

## What gets published

Each entry table has these columns: `id` (the row's own key), `element_id`, `site_id`, `site`,
`uid`, `status` (`live`, `pending` or `expired`), `title`, `slug`, `uri`, `url`, `post_date`,
`expiry_date`, `author_ids`, `parent_id`, `level`, `position`, `created_at`, `updated_at`. After
those comes one column per field, in snake case. There is **one row per entry per site**. Disabled
entries, drafts and revisions are never published. Dates are stored in UTC.

| Craft field | Kind | Rust | Go | Column |
|---|---|---|---|---|
| Plain Text, Email | text | `Option<String>` | `*string` | text |
| CKEditor, Markdown | richText | `Option<String>` (HTML; reference tags resolved, Markdown rendered) | `*string` | text |
| Number (no decimals), Range | integer | `Option<i64>` | `*int64` | bigint |
| Number (decimals) | float | `Option<f64>` | `*float64` | double |
| Lightswitch | boolean | `bool` | `bool` | boolean |
| Date, Time | date | `Option<Timestamp>` | `*time.Time` | datetime (UTC) |
| Dropdown, Radio, Button Group | option | `Option<String>` | `*string` | varchar |
| Checkboxes, Multi-select | options | `Json<Vec<String>>` | `db.JSON[[]string]` | json |
| Color | color | `Option<String>` | `*string` | varchar |
| Entries, Assets, Users | relation | `Json<Vec<i64>>` (element IDs, in order) | `db.JSON[[]int64]` | json |
| Matrix, Content Block | blocks | `Json<Vec<…Enum>>` | `db.JSON[[]…]` | json |
| Table | table | `Json<Vec<Map<String, Value>>>` | `db.JSON[[]map[string]any]` | json |
| Link | link | `Option<Json<Link>>` | `*db.JSON[Link]` | json |
| Money | money | `Option<Json<Money>>` (minor units) | `*db.JSON[Money]` | json |
| Addresses, anything else | json | `Option<serde_json::Value>` | `*db.JSON[json.RawMessage]` | json |

Each asset relation also gets a loader that returns the assets in the field's order. In Rust it's
`post.featured_image_assets().await?`; in Go it's `post.FeaturedImageAssets(ctx)`.

Plugins can map their own field types to a kind. See [docs/EXTENDING.md](docs/EXTENDING.md).

### JSON instead of, or as well as, tables

Set **Publish to** to *JSON files* or *Both*. Dovetail then writes `contract.json` and one
`<table>.json` per type to `@storage/dovetail` (configurable). Each file is rewritten whole, and
atomically. This suits small and medium sites, and readers that have no database access. On large
sites, publish to tables.

## Command line

```sh
php artisan dovetail:contract                          # what's published, what would change
php artisan dovetail:contract --fail-on-changes        # exit 1 if the model has drifted (CI)
php artisan dovetail:contract:publish --yes [--now]    # publish; --now fills tables without the queue
php artisan dovetail:contract:export [--draft] [--file=contract.json]
php artisan dovetail:generate rust|go [--output=path] [--draft] [--check]
php artisan dovetail:sync [--type=blog.article]        # refill from scratch
php artisan dovetail:sync:element 42
```

Dovetail 5's command names still work through `php craft` (`php craft dovetail/contract/publish`).

`dovetail:generate rust --output=… --check` exits 1 when the committed file doesn't match the
published contract. Put it in CI next to your Rust build.

## Settings

Under **Settings → Plugins → Dovetail**. All of them can also be set in `config/craft/dovetail.php`,
which wins over the control panel:

```php
return [
    'publishTo' => 'tables',      // tables | json | both
    'sections' => '*',            // or ['blog', 'pages']
    'publishAssets' => true,
    'volumes' => '*',
    'jsonPath' => '@storage/dovetail',
    'autoSync' => true,
    'useQueue' => true,
    'defaultLanguage' => 'rust',  // rust | go
    'goPackage' => 'dovetail',
];
```

## Permissions

Dovetail is for admins only, in the same way Settings → Fields is. Publishing doesn't need
`allowAdminChanges`, because it writes Dovetail's own tables rather than project config. Publishing
on production after a deploy is the normal workflow.

## Limits

- Users aren't published. Relations to users carry IDs only.
- Craft 6 has no categories or tags. A contract published on Craft 5 that related to them is read
  as before, but the next publish on Craft 6 reports those fields as changed.
- The assets table carries file data (`url`, `width`, `height`, `alt`…), not the custom fields of
  asset field layouts.
- A relation lists only targets that are live in that site. Matrix blocks list only enabled ones.
- Matrix fields nested more than eight levels deep are published as plain JSON.

## Verifying it yourself

Running the tests needs Docker. They don't need PHP, Rust or Go on the host.

```sh
vendor/bin/pest                                     # core + Craft 6 on in-memory SQLite
tests/compile/run.sh                                # generated code vs. the real crates
ddev exec php /path/to/craft-dovetail/tests/Harness/check.php   # 69 checks on a real Craft 6 site (MySQL)
tests/runtime/run.sh ~/Sites/your-craft6-ddev-site  # real Laravel Rust and Go apps read every row
```

The Harness check builds and removes its own content model, volume and second site; on a shared
site, run it under whatever lock the site uses.

## Troubleshooting

- **Saves don't reach the tables.** Syncs go through the queue; make sure a worker is running
  (`php artisan queue:work`), or turn off **Use the queue**. `php artisan dovetail:sync` refills
  everything.
- **“The tables were last published from contract …”** The tables and the history disagree, for
  example after restoring a database. Publish again, or run `dovetail:sync`.
- **Settings don't save.** With `allowAdminChanges` off, plugin settings are read-only. Use
  `config/craft/dovetail.php`.
- **Upgrading from Craft 5:** see [UPGRADING.md](UPGRADING.md).

Full documentation: [justinholt.com/plugins/craft-dovetail](https://justinholt.com/plugins/craft-dovetail/docs)
