<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Services;

use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JustinHoltWeb\Dovetail\Contract\Contract;
use JustinHoltWeb\Dovetail\Contract\Kind;
use JustinHoltWeb\Dovetail\Contract\TableSchema;
use JustinHoltWeb\Dovetail\Contract\TypeDef;

/**
 * Creates the published tables and keeps their rows current.
 *
 * The tables belong to Dovetail and are rebuilt rather than migrated: a published table is a
 * projection of Craft's content, so dropping and refilling it loses nothing.
 *
 * Contracts record full table names (prefix included) because that's what a consumer queries.
 * Laravel's schema and query builders add the connection's prefix themselves, so everything here
 * works with the unprefixed name.
 */
class TableWriter
{
    public const string META_TABLE = 'dovetail_meta';

    public function db(): Connection
    {
        return DB::connection();
    }

    /** A contract's full table name, without the connection prefix Laravel adds back. */
    public function local(string $fullName): string
    {
        $prefix = (string) $this->db()->getTablePrefix();

        return $prefix !== '' && str_starts_with($fullName, $prefix) ? substr($fullName, strlen($prefix)) : $fullName;
    }

    public function exists(Contract $contract, TypeDef $type): bool
    {
        return $type->table !== null && Schema::hasTable($type->table);
    }

    /**
     * Drops and recreates a type's table, empty.
     */
    public function rebuild(Contract $contract, TypeDef $type): void
    {
        $name = $type->table;
        if ($name === null) {
            return;
        }

        Schema::dropIfExists($name);

        Schema::create($name, function (Blueprint $table) use ($type, $name): void {
            foreach (TableSchema::columns($type) as $column) {
                $definition = match ($column['type']) {
                    'pk' => $table->bigIncrements($column['name']),
                    TableSchema::BIGINT => $table->bigInteger($column['name']),
                    TableSchema::INT => $table->integer($column['name']),
                    TableSchema::STRING => $table->string($column['name'], $column['length'] ?? 255),
                    TableSchema::TEXT => $table->text($column['name']),
                    TableSchema::BOOLEAN => $table->boolean($column['name'])->default(false),
                    TableSchema::DATETIME => $table->dateTime($column['name']),
                    TableSchema::DOUBLE => $table->double($column['name']),
                    TableSchema::JSON => $table->json($column['name']),
                    TableSchema::UID => $table->char($column['name'], 36),
                    default => $table->text($column['name']),
                };

                if ($column['type'] !== 'pk') {
                    $definition->nullable($column['nullable']);
                }
            }

            $table->unique(['element_id', 'site_id'], $this->indexName($name, 'row'));

            foreach (TableSchema::indexes($type) as $indexed) {
                $table->index([$indexed], $this->indexName($name, $indexed));
            }
        });
    }

    /**
     * @param  string  $fullName  A contract table name, prefix included.
     */
    public function drop(string $fullName): void
    {
        Schema::dropIfExists($this->local($fullName));
    }

    public function truncate(Contract $contract, TypeDef $type): void
    {
        if ($this->exists($contract, $type)) {
            $this->db()->table((string) $type->table)->truncate();
        }
    }

    /**
     * Inserts or replaces the row for one element in one site.
     *
     * @param  array<string, mixed>  $row  From the projector.
     */
    public function upsert(Contract $contract, TypeDef $type, array $row): void
    {
        if ($type->table === null) {
            return;
        }

        $values = $this->encode($type, $row);
        $update = array_values(array_diff(array_keys($values), ['element_id', 'site_id']));

        $this->db()->table($type->table)->upsert([$values], ['element_id', 'site_id'], $update);
    }

    /**
     * Removes an element's rows, in every site or in the ones given.
     *
     * @param  list<int>|null  $siteIds
     */
    public function delete(Contract $contract, TypeDef $type, int $elementId, ?array $siteIds = null): void
    {
        if (! $this->exists($contract, $type)) {
            return;
        }

        $query = $this->db()->table((string) $type->table)->where('element_id', $elementId);
        if ($siteIds !== null) {
            $query->whereIn('site_id', $siteIds);
        }

        $query->delete();
    }

    /**
     * Removes an element's rows in the sites it's no longer published in.
     *
     * @param  list<int>  $keepSiteIds
     */
    public function deleteOtherSites(Contract $contract, TypeDef $type, int $elementId, array $keepSiteIds): void
    {
        if (! $this->exists($contract, $type)) {
            return;
        }

        $query = $this->db()->table((string) $type->table)->where('element_id', $elementId);
        if ($keepSiteIds !== []) {
            $query->whereNotIn('site_id', $keepSiteIds);
        }

        $query->delete();
    }

    public function count(Contract $contract, TypeDef $type): ?int
    {
        if (! $this->exists($contract, $type)) {
            return null;
        }

        return $this->db()->table((string) $type->table)->count();
    }

    /**
     * @param  array<string, string>  $values  name => value
     */
    public function writeMeta(array $values): void
    {
        foreach ($values as $name => $value) {
            $this->db()->table(self::META_TABLE)->upsert([['name' => $name, 'value' => $value]], ['name'], ['value']);
        }
    }

    /**
     * @return array<string, string|null>
     */
    public function readMeta(): array
    {
        if (! Schema::hasTable(self::META_TABLE)) {
            return [];
        }

        /** @var array<string, string|null> */
        return $this->db()->table(self::META_TABLE)->pluck('value', 'name')->all();
    }

    /**
     * Dates to the database's DATETIME format in UTC (which is how Craft stores its own), JSON
     * columns to JSON text. Unlike Yii, Laravel's query builder binds arrays as they are, so the
     * encoding happens here.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function encode(TypeDef $type, array $row): array
    {
        $jsonColumns = ['author_ids' => true];
        foreach ($type->fields as $field) {
            if (Kind::isJson($field->kind)) {
                $jsonColumns[$field->column] = true;
            }
        }

        $out = [];
        foreach ($row as $column => $value) {
            if ($value instanceof DateTimeInterface) {
                $value = $value->format('Y-m-d H:i:s');
            } elseif (isset($jsonColumns[$column])) {
                $value = $value === null ? null : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
            } elseif (is_bool($value)) {
                $value = $value ? 1 : 0;
            }
            $out[$column] = $value;
        }

        return $out;
    }

    private function indexName(string $table, string $suffix): string
    {
        return 'idx_'.substr(hash('crc32b', $table.':'.$suffix), 0, 8).'_'.substr((string) preg_replace('/[^a-z0-9_]/', '', $suffix), 0, 40);
    }
}
