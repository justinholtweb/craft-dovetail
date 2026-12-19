<?php

namespace justinholtweb\dovetail\services;

use Craft;
use craft\db\Connection;
use craft\db\Query;
use DateTimeInterface;
use justinholtweb\dovetail\contract\Contract;
use justinholtweb\dovetail\contract\Kind;
use justinholtweb\dovetail\contract\TableSchema;
use justinholtweb\dovetail\contract\TypeDef;
use yii\base\Component;
use yii\db\JsonExpression;
use yii\db\Schema;

/**
 * Creates the published tables and keeps their rows current.
 *
 * The tables belong to Dovetail and are rebuilt rather than migrated: a published table is a
 * projection of Craft's content, so dropping and refilling it loses nothing.
 */
class TableWriter extends Component
{
    public const META_TABLE = '{{%dovetail_meta}}';

    public function db(): Connection
    {
        return Craft::$app->getDb();
    }

    public function exists(Contract $contract, TypeDef $type): bool
    {
        $name = $contract->tableName($type);

        return $name !== null && $this->db()->tableExists($name);
    }

    /**
     * Drops and recreates a type's table, empty.
     */
    public function rebuild(Contract $contract, TypeDef $type): void
    {
        $name = $contract->tableName($type);
        if ($name === null) {
            return;
        }

        $db = $this->db();
        $schema = $db->getSchema();

        $this->drop($name);

        $columns = [];
        foreach (TableSchema::columns($type) as $column) {
            $builder = match ($column['type']) {
                'pk' => $schema->createColumnSchemaBuilder(Schema::TYPE_BIGPK),
                TableSchema::BIGINT => $schema->createColumnSchemaBuilder(Schema::TYPE_BIGINT),
                TableSchema::INT => $schema->createColumnSchemaBuilder(Schema::TYPE_INTEGER),
                TableSchema::STRING => $schema->createColumnSchemaBuilder(Schema::TYPE_STRING, $column['length'] ?? 255),
                TableSchema::TEXT => $schema->createColumnSchemaBuilder(Schema::TYPE_TEXT),
                TableSchema::BOOLEAN => $schema->createColumnSchemaBuilder(Schema::TYPE_BOOLEAN)->defaultValue(false),
                TableSchema::DATETIME => $schema->createColumnSchemaBuilder(Schema::TYPE_DATETIME),
                TableSchema::DOUBLE => $schema->createColumnSchemaBuilder(Schema::TYPE_DOUBLE),
                TableSchema::JSON => $schema->createColumnSchemaBuilder(Schema::TYPE_JSON),
                TableSchema::UID => $schema->createColumnSchemaBuilder(Schema::TYPE_CHAR, 36),
                default => throw new \InvalidArgumentException("Unknown column type “{$column['type']}”."),
            };

            if ($column['type'] !== 'pk') {
                $column['nullable'] ? $builder->null() : $builder->notNull();
            }

            $columns[$column['name']] = $builder;
        }

        $db->createCommand()->createTable($name, $columns)->execute();
        $db->createCommand()->createIndex($this->indexName($name, 'row'), $name, ['element_id', 'site_id'], true)->execute();

        foreach (TableSchema::indexes($type) as $indexed) {
            $db->createCommand()->createIndex($this->indexName($name, $indexed), $name, [$indexed])->execute();
        }

        $schema->refreshTableSchema($name);
    }

    public function drop(string $table): void
    {
        $db = $this->db();
        if ($db->tableExists($table)) {
            $db->createCommand()->dropTable($table)->execute();
        }
    }

    public function truncate(Contract $contract, TypeDef $type): void
    {
        $name = $contract->tableName($type);
        if ($name !== null && $this->db()->tableExists($name)) {
            $this->db()->createCommand()->truncateTable($name)->execute();
        }
    }

    /**
     * Inserts or replaces the row for one element in one site.
     *
     * @param array<string, mixed> $row From the projector.
     */
    public function upsert(Contract $contract, TypeDef $type, array $row): void
    {
        $name = $contract->tableName($type);
        if ($name === null) {
            return;
        }

        $values = $this->encode($type, $row);
        $update = $values;
        unset($update['element_id'], $update['site_id']);

        $this->db()->createCommand()
            ->upsert($name, $values, $update, [], false)
            ->execute();
    }

    /**
     * Removes an element's rows, in every site or in the ones given.
     *
     * @param list<int>|null $siteIds
     */
    public function delete(Contract $contract, TypeDef $type, int $elementId, ?array $siteIds = null): void
    {
        $name = $contract->tableName($type);
        if ($name === null || !$this->db()->tableExists($name)) {
            return;
        }

        $condition = ['element_id' => $elementId];
        if ($siteIds !== null) {
            $condition['site_id'] = $siteIds;
        }

        $this->db()->createCommand()->delete($name, $condition)->execute();
    }

    /**
     * Removes an element's rows in the sites it's no longer published in.
     *
     * @param list<int> $keepSiteIds
     */
    public function deleteOtherSites(Contract $contract, TypeDef $type, int $elementId, array $keepSiteIds): void
    {
        $name = $contract->tableName($type);
        if ($name === null || !$this->db()->tableExists($name)) {
            return;
        }

        $condition = ['element_id' => $elementId];
        if ($keepSiteIds !== []) {
            $condition = ['and', $condition, ['not in', 'site_id', $keepSiteIds]];
        }

        $this->db()->createCommand()->delete($name, $condition)->execute();
    }

    public function count(Contract $contract, TypeDef $type): ?int
    {
        $name = $contract->tableName($type);
        if ($name === null || !$this->db()->tableExists($name)) {
            return null;
        }

        return (int)(new Query())->from($name)->count();
    }

    /**
     * @param array<string, string> $values name => value
     */
    public function writeMeta(array $values): void
    {
        foreach ($values as $name => $value) {
            $this->db()->createCommand()
                ->upsert(self::META_TABLE, ['name' => $name, 'value' => $value], ['value' => $value], [], false)
                ->execute();
        }
    }

    /**
     * @return array<string, string|null>
     */
    public function readMeta(): array
    {
        if (!$this->db()->tableExists(self::META_TABLE)) {
            return [];
        }

        return (new Query())->select(['value', 'name'])->from(self::META_TABLE)->indexBy('name')->column();
    }

    /**
     * Dates to the database's DATETIME format in UTC (which is how Craft stores its own), JSON
     * columns to JSON expressions.
     *
     * @param array<string, mixed> $row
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
                // Yii encodes values bound for JSON columns itself (JsonExpression). Encoding
                // here too would store a JSON string of JSON. A bare string is wrapped so it
                // still lands as a JSON string rather than being taken for SQL.
                $value = $value === null ? null : new JsonExpression($value);
            } elseif (is_bool($value)) {
                $value = $value ? 1 : 0;
            }
            $out[$column] = $value;
        }

        return $out;
    }

    private function indexName(string $table, string $suffix): string
    {
        $raw = $this->db()->getSchema()->getRawTableName($table);

        return 'idx_' . substr(hash('crc32b', $raw . ':' . $suffix), 0, 8) . '_' . substr(preg_replace('/[^a-z0-9_]/', '', $suffix), 0, 40);
    }
}
