<?php

namespace justinholtweb\dovetail\generators;

use justinholtweb\dovetail\contract\Contract;
use justinholtweb\dovetail\contract\FieldDef;
use justinholtweb\dovetail\contract\Kind;
use justinholtweb\dovetail\contract\Naming;
use justinholtweb\dovetail\contract\TypeDef;

/**
 * Laravel Rust models (`laravel-rust` 0.4, `#[model]`) for every published table, with serde
 * types for the blocks, links and money values stored inside their JSON columns.
 *
 * The output is one module file. Drop it in `src/models/dovetail.rs`, add `pub mod dovetail;`
 * and depend on `serde` (with `derive`) and `serde_json` beside `laravel-rust`.
 */
final class RustGenerator implements GeneratorInterface
{
    /** Methods `#[model]` generates; a field may not share their names (laravel-rust 0.4). */
    public const MODEL_RESERVED = [
        'query', 'all', 'find', 'find_or_fail', 'find_many', 'first_where', 'create', 'destroy',
        'first_or_create', 'update_or_create', 'insert', 'upsert', 'update', 'increment', 'decrement',
        'delete', 'fresh', 'refresh', 'is', 'is_not', 'load', 'load_where', 'load_missing', 'load_count',
        'load_exists', 'load_sum', 'load_max', 'load_min', 'load_avg', 'without_relations', 'replicate',
        'delete_quietly', 'fill', 'quietly', 'factory',
    ];

    public const KEYWORDS = [
        'as', 'break', 'const', 'continue', 'crate', 'else', 'enum', 'extern', 'false', 'fn', 'for',
        'if', 'impl', 'in', 'let', 'loop', 'match', 'mod', 'move', 'mut', 'pub', 'ref', 'return',
        'self', 'static', 'struct', 'super', 'trait', 'true', 'type', 'unsafe', 'use', 'where', 'while',
        'async', 'await', 'dyn', 'abstract', 'become', 'box', 'do', 'final', 'macro', 'override', 'priv',
        'typeof', 'unsized', 'virtual', 'yield', 'try', 'gen',
    ];

    public static function handle(): string
    {
        return 'rust';
    }

    public static function displayName(): string
    {
        return 'Rust (Laravel Rust)';
    }

    public function fileName(): string
    {
        return 'dovetail.rs';
    }

    public function generate(Contract $contract): string
    {
        $out = [];

        foreach (Comments::header($contract, 'rust') as $line) {
            $out[] = rtrim('//! ' . $line);
        }
        $out[] = '//!';
        $out[] = '//! Add `pub mod dovetail;` to `src/models/mod.rs`. Needs `serde` (with the `derive` feature)';
        $out[] = '//! and `serde_json` in Cargo.toml beside `laravel-rust`.';
        $out[] = '';
        $out[] = '#![allow(dead_code, unused_imports, clippy::all)]';
        $out[] = '';
        $out[] = 'use laravel::db::Json;';
        $out[] = 'use laravel::model::model;';
        $out[] = 'use laravel::time::Timestamp;';
        $out[] = 'use serde::{Deserialize, Serialize};';
        $out[] = '';
        $out[] = '/// The contract this file was generated from. `DovetailMeta::is_current()` compares it with the';
        $out[] = '/// contract the database was last published from.';
        $out[] = sprintf('pub const CONTRACT_HASH: &str = "%s";', $contract->hash());
        $out[] = '';
        array_push($out, ...$this->meta($contract));
        array_push($out, ...$this->shared());

        foreach ($contract->tableTypes() as $type) {
            array_push($out, ...$this->model($contract, $type));
        }

        foreach ($contract->types as $type) {
            foreach ($type->fields as $field) {
                if ($field->kind === Kind::BLOCKS) {
                    array_push($out, ...$this->blockEnum($contract, $field));
                }
            }
        }

        foreach ($contract->blockTypes() as $type) {
            array_push($out, ...$this->blockStruct($type));
        }

        return rtrim(implode("\n", $out)) . "\n";
    }

    /**
     * @return list<string>
     */
    private function meta(Contract $contract): array
    {
        return [
            '/// Dovetail’s bookkeeping: one row per name, such as `contract_hash` and `published_at`.',
            sprintf('#[model(table = "%sdovetail_meta")]', $contract->tablePrefix),
            'pub struct DovetailMeta {',
            '    #[key]',
            '    pub name: String,',
            '    pub value: Option<String>,',
            '}',
            '',
            'impl DovetailMeta {',
            '    /// Whether the tables were published from the same contract as this file. When this is',
            '    /// false, regenerate the file: a column may have moved under you.',
            '    pub async fn is_current() -> laravel::Result<bool> {',
            '        let published = Self::find("contract_hash".to_string()).await?;',
            '',
            '        Ok(published.and_then(|row| row.value).as_deref() == Some(CONTRACT_HASH))',
            '    }',
            '}',
            '',
        ];
    }

    /**
     * @return list<string>
     */
    private function shared(): array
    {
        return [
            '/// A Link field’s value.',
            '#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]',
            '#[serde(default)]',
            'pub struct Link {',
            '    /// What the link points at: `url`, `entry`, `asset`, `email`, `tel`…',
            '    #[serde(rename = "type")]',
            '    pub link_type: Option<String>,',
            '    pub value: Option<String>,',
            '    pub url: Option<String>,',
            '    pub label: Option<String>,',
            '    pub target: Option<String>,',
            '    /// The linked element’s ID, when the link points at one.',
            '    pub element_id: Option<i64>,',
            '}',
            '',
            '/// A Money field’s value. `amount` is in the currency’s minor unit (cents), as a string so it',
            '/// survives any size.',
            '#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]',
            '#[serde(default)]',
            'pub struct Money {',
            '    pub amount: String,',
            '    pub currency: String,',
            '}',
            '',
        ];
    }

    /**
     * @return list<string>
     */
    private function model(Contract $contract, TypeDef $type): array
    {
        $out = [];
        $out[] = '/// ' . Comments::clean($type->label !== '' ? $type->label : $type->name)
            . ($type->role === TypeDef::ROLE_ENTRY ? " (`{$type->key}`)" : ' (assets)');
        $out[] = sprintf('#[model(table = "%s")]', $contract->tableName($type));
        $out[] = "pub struct {$type->name} {";

        if ($type->role === TypeDef::ROLE_ASSET) {
            $base = [
                ['id', 'i64', 'The row’s own key. Use `element_id` to refer to the asset.'],
                ['element_id', 'i64', 'The asset’s ID in Craft; what relation fields store.'],
                ['site_id', 'i64', null],
                ['site', 'String', 'The site handle.'],
                ['uid', 'String', null],
                ['volume', 'String', 'The volume handle.'],
                ['folder', 'Option<String>', 'The folder path inside the volume.'],
                ['filename', 'String', null],
                ['kind', 'String', 'Craft’s file kind: `image`, `pdf`, `video`…'],
                ['title', 'Option<String>', null],
                ['alt', 'Option<String>', null],
                ['url', 'Option<String>', 'Absent when the volume has no public URL.'],
                ['mime_type', 'Option<String>', null],
                ['size', 'Option<i64>', 'In bytes.'],
                ['width', 'Option<i64>', null],
                ['height', 'Option<i64>', null],
                ['created_at', 'Timestamp', null],
                ['updated_at', 'Timestamp', null],
            ];
        } else {
            $base = [
                ['id', 'i64', 'The row’s own key. Use `element_id` to refer to the entry.'],
                ['element_id', 'i64', 'The entry’s ID in Craft; what relation fields store.'],
                ['site_id', 'i64', null],
                ['site', 'String', 'The site handle.'],
                ['uid', 'String', null],
                ['status', 'String', '`live`, `pending` (post date ahead) or `expired`. Disabled entries aren’t published.'],
                ['title', 'Option<String>', null],
                ['slug', 'Option<String>', null],
                ['uri', 'Option<String>', null],
                ['url', 'Option<String>', null],
                ['post_date', 'Option<Timestamp>', null],
                ['expiry_date', 'Option<Timestamp>', null],
                ['author_ids', 'Json<Vec<i64>>', 'Craft user IDs.'],
                ['parent_id', 'Option<i64>', 'The parent entry’s `element_id`, in a structure.'],
                ['level', 'Option<i64>', 'Depth in a structure, from 1.'],
                ['position', 'Option<i64>', 'Order in a structure.'],
                ['created_at', 'Timestamp', null],
                ['updated_at', 'Timestamp', null],
            ];
        }

        foreach ($base as [$name, $rustType, $doc]) {
            if ($doc !== null) {
                $out[] = "    /// {$doc}";
            }
            $out[] = "    pub {$name}: {$rustType},";
        }

        foreach ($type->fields as $field) {
            $out[] = '    /// ' . Comments::field($field);
            $ident = self::modelIdent($field->column);
            if ($ident !== $field->column) {
                $out[] = sprintf('    #[column("%s")]', $field->column);
            }
            $out[] = "    pub {$ident}: " . $this->columnType($field) . ',';
        }

        $out[] = '}';
        $out[] = '';

        $helpers = $this->assetHelpers($contract, $type);
        if ($helpers !== []) {
            $out[] = "impl {$type->name} {";
            array_push($out, ...$helpers);
            $out[] = '}';
            $out[] = '';
        }

        return $out;
    }

    /**
     * A loader per asset relation field, returning the assets in the order the field holds them.
     *
     * @return list<string>
     */
    private function assetHelpers(Contract $contract, TypeDef $type): array
    {
        $asset = $contract->assetType();
        if ($asset === null || $type->role !== TypeDef::ROLE_ENTRY) {
            return [];
        }

        $out = [];
        foreach ($type->fields as $field) {
            if ($field->kind !== Kind::RELATION || $field->target !== Kind::TARGET_ASSETS) {
                continue;
            }

            $ident = self::modelIdent($field->column);
            if ($out !== []) {
                $out[] = '';
            }
            $out[] = "    /// The assets in `{$field->handle}`, in the order the field lists them, for this entry’s site.";
            $out[] = "    pub async fn {$field->column}_assets(&self) -> laravel::Result<Vec<{$asset->name}>> {";
            $out[] = "        let ids = self.{$ident}.0.clone();";
            $out[] = "        let mut assets = {$asset->name}::query()";
            $out[] = "            .filter({$asset->name}::element_id.is_in(ids.clone()))";
            $out[] = "            .filter({$asset->name}::site_id.eq(self.site_id))";
            $out[] = '            .get()';
            $out[] = '            .await?;';
            $out[] = '        assets.sort_by_key(|asset| ids.iter().position(|id| *id == asset.element_id));';
            $out[] = '';
            $out[] = '        Ok(assets)';
            $out[] = '    }';
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function blockEnum(Contract $contract, FieldDef $field): array
    {
        $out = [];
        $out[] = '/// One block of `' . $field->handle . '`. Blocks of a type added in Craft after this file was';
        $out[] = '/// generated read as `Unknown` until you regenerate.';
        $out[] = '#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]';
        $out[] = '#[serde(tag = "type")]';
        $out[] = "pub enum {$field->blockEnum} {";

        $taken = ['unknown' => true];
        foreach ($field->blocks as $key) {
            $block = $contract->type($key);
            if ($block === null) {
                continue;
            }
            $variant = Naming::unique(Naming::pascal((string)$block->entryType), $taken);
            $out[] = sprintf('    #[serde(rename = "%s")]', $block->entryType);
            $out[] = "    {$variant}({$block->name}),";
        }

        $out[] = '    #[serde(other)]';
        $out[] = '    Unknown,';
        $out[] = '}';
        $out[] = '';

        return $out;
    }

    /**
     * @return list<string>
     */
    private function blockStruct(TypeDef $type): array
    {
        $out = [];
        $out[] = '/// ' . Comments::clean($type->label !== '' ? $type->label : $type->name) . " block (`{$type->entryType}`)";
        $out[] = '#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]';
        $out[] = "pub struct {$type->name} {";
        $out[] = '    /// The nested entry’s ID in Craft.';
        $out[] = '    pub id: i64,';
        $out[] = '    #[serde(default)]';
        $out[] = '    pub title: Option<String>,';

        $taken = ['id' => true, 'title' => true];
        foreach ($type->fields as $field) {
            $ident = Naming::unique(self::serdeIdent(Naming::snake($field->column)), $taken);
            $out[] = '    /// ' . Comments::field($field);
            $attrs = [];
            if ($ident !== $field->column) {
                $attrs[] = sprintf('rename = "%s"', $field->column);
            }
            if (!str_starts_with($this->nestedType($field), 'Option<')) {
                $attrs[] = 'default';
            }
            if ($attrs !== []) {
                $out[] = '    #[serde(' . implode(', ', $attrs) . ')]';
            }
            $out[] = "    pub {$ident}: " . $this->nestedType($field) . ',';
        }

        $out[] = '}';
        $out[] = '';

        return $out;
    }

    /** A field's type as a model column. */
    private function columnType(FieldDef $field): string
    {
        return match ($field->kind) {
            Kind::TEXT, Kind::RICH_TEXT, Kind::OPTION, Kind::COLOR => 'Option<String>',
            Kind::INTEGER => 'Option<i64>',
            Kind::FLOAT => 'Option<f64>',
            Kind::BOOLEAN => 'bool',
            Kind::DATE => 'Option<Timestamp>',
            Kind::OPTIONS => 'Json<Vec<String>>',
            Kind::RELATION => 'Json<Vec<i64>>',
            Kind::BLOCKS => "Json<Vec<{$field->blockEnum}>>",
            Kind::TABLE => 'Json<Vec<serde_json::Map<String, serde_json::Value>>>',
            Kind::LINK => 'Option<Json<Link>>',
            Kind::MONEY => 'Option<Json<Money>>',
            default => 'Option<serde_json::Value>',
        };
    }

    /** A field's type inside a JSON document (a block). */
    private function nestedType(FieldDef $field): string
    {
        return match ($field->kind) {
            Kind::TEXT, Kind::RICH_TEXT, Kind::OPTION, Kind::COLOR => 'Option<String>',
            Kind::INTEGER => 'Option<i64>',
            Kind::FLOAT => 'Option<f64>',
            Kind::BOOLEAN => 'bool',
            Kind::DATE => 'Option<Timestamp>',
            Kind::OPTIONS => 'Vec<String>',
            Kind::RELATION => 'Vec<i64>',
            Kind::BLOCKS => "Vec<{$field->blockEnum}>",
            Kind::TABLE => 'Vec<serde_json::Map<String, serde_json::Value>>',
            Kind::LINK => 'Option<Link>',
            Kind::MONEY => 'Option<Money>',
            default => 'serde_json::Value',
        };
    }

    /** A model field name: the column, unless Rust or `#[model]` won't take it. */
    public static function modelIdent(string $column): string
    {
        if (in_array($column, self::KEYWORDS, true) || in_array($column, self::MODEL_RESERVED, true)) {
            return $column . '_';
        }

        return $column;
    }

    /** A plain struct field name (serde renames it back to the handle). */
    public static function serdeIdent(string $snake): string
    {
        return in_array($snake, self::KEYWORDS, true) ? $snake . '_' : $snake;
    }
}
