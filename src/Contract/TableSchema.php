<?php

namespace JustinHoltWeb\Dovetail\Contract;

/**
 * The columns of a published table, described without reference to any database layer.
 *
 * The Craft 5 and Craft 6 lines each turn these into DDL with their own schema builder; the
 * signature is what decides whether a table has to be rebuilt when a contract is republished.
 */
final class TableSchema
{
    public const BIGINT = 'bigint';
    public const INT = 'int';
    public const STRING = 'string';
    public const TEXT = 'text';
    public const BOOLEAN = 'boolean';
    public const DATETIME = 'datetime';
    public const DOUBLE = 'double';
    public const JSON = 'json';
    public const UID = 'uid';

    /**
     * @return list<array{name: string, type: string, nullable: bool, length?: int}>
     */
    public static function columns(TypeDef $type): array
    {
        $columns = $type->role === TypeDef::ROLE_ASSET ? self::assetColumns() : self::entryColumns();

        foreach ($type->fields as $field) {
            $columns[] = self::fieldColumn($field);
        }

        return $columns;
    }

    /**
     * @return list<string>
     */
    public static function indexes(TypeDef $type): array
    {
        return $type->role === TypeDef::ROLE_ASSET
            ? ['site_id', 'volume']
            : ['site_id', 'post_date', 'slug'];
    }

    /**
     * A fingerprint of the table's shape. Two contracts that give a type the same signature can
     * share its table; anything else means drop, recreate and backfill.
     */
    public static function signature(TypeDef $type): string
    {
        return hash('sha256', json_encode([
            'role' => $type->role,
            'table' => $type->table,
            'columns' => self::columns($type),
        ]));
    }

    /**
     * @return array{name: string, type: string, nullable: bool, length?: int}
     */
    public static function fieldColumn(FieldDef $field): array
    {
        $nullable = $field->isNullable();

        return match ($field->kind) {
            Kind::INTEGER => ['name' => $field->column, 'type' => self::BIGINT, 'nullable' => $nullable],
            Kind::FLOAT => ['name' => $field->column, 'type' => self::DOUBLE, 'nullable' => $nullable],
            Kind::BOOLEAN => ['name' => $field->column, 'type' => self::BOOLEAN, 'nullable' => false],
            Kind::DATE => ['name' => $field->column, 'type' => self::DATETIME, 'nullable' => $nullable],
            Kind::OPTION => ['name' => $field->column, 'type' => self::STRING, 'nullable' => $nullable, 'length' => 255],
            Kind::COLOR => ['name' => $field->column, 'type' => self::STRING, 'nullable' => $nullable, 'length' => 32],
            Kind::TEXT, Kind::RICH_TEXT => ['name' => $field->column, 'type' => self::TEXT, 'nullable' => $nullable],
            default => ['name' => $field->column, 'type' => self::JSON, 'nullable' => $nullable],
        };
    }

    /**
     * @return list<array{name: string, type: string, nullable: bool, length?: int}>
     */
    private static function entryColumns(): array
    {
        return [
            ['name' => 'id', 'type' => 'pk', 'nullable' => false],
            ['name' => 'element_id', 'type' => self::BIGINT, 'nullable' => false],
            ['name' => 'site_id', 'type' => self::BIGINT, 'nullable' => false],
            ['name' => 'site', 'type' => self::STRING, 'nullable' => false, 'length' => 255],
            ['name' => 'uid', 'type' => self::UID, 'nullable' => false],
            ['name' => 'status', 'type' => self::STRING, 'nullable' => false, 'length' => 16],
            ['name' => 'title', 'type' => self::TEXT, 'nullable' => true],
            ['name' => 'slug', 'type' => self::STRING, 'nullable' => true, 'length' => 255],
            ['name' => 'uri', 'type' => self::TEXT, 'nullable' => true],
            ['name' => 'url', 'type' => self::TEXT, 'nullable' => true],
            ['name' => 'post_date', 'type' => self::DATETIME, 'nullable' => true],
            ['name' => 'expiry_date', 'type' => self::DATETIME, 'nullable' => true],
            ['name' => 'author_ids', 'type' => self::JSON, 'nullable' => false],
            ['name' => 'parent_id', 'type' => self::BIGINT, 'nullable' => true],
            ['name' => 'level', 'type' => self::BIGINT, 'nullable' => true],
            ['name' => 'position', 'type' => self::BIGINT, 'nullable' => true],
            ['name' => 'created_at', 'type' => self::DATETIME, 'nullable' => false],
            ['name' => 'updated_at', 'type' => self::DATETIME, 'nullable' => false],
        ];
    }

    /**
     * @return list<array{name: string, type: string, nullable: bool, length?: int}>
     */
    private static function assetColumns(): array
    {
        return [
            ['name' => 'id', 'type' => 'pk', 'nullable' => false],
            ['name' => 'element_id', 'type' => self::BIGINT, 'nullable' => false],
            ['name' => 'site_id', 'type' => self::BIGINT, 'nullable' => false],
            ['name' => 'site', 'type' => self::STRING, 'nullable' => false, 'length' => 255],
            ['name' => 'uid', 'type' => self::UID, 'nullable' => false],
            ['name' => 'volume', 'type' => self::STRING, 'nullable' => false, 'length' => 255],
            ['name' => 'folder', 'type' => self::TEXT, 'nullable' => true],
            ['name' => 'filename', 'type' => self::STRING, 'nullable' => false, 'length' => 255],
            ['name' => 'kind', 'type' => self::STRING, 'nullable' => false, 'length' => 50],
            ['name' => 'title', 'type' => self::TEXT, 'nullable' => true],
            ['name' => 'alt', 'type' => self::TEXT, 'nullable' => true],
            ['name' => 'url', 'type' => self::TEXT, 'nullable' => true],
            ['name' => 'mime_type', 'type' => self::STRING, 'nullable' => true, 'length' => 255],
            ['name' => 'size', 'type' => self::BIGINT, 'nullable' => true],
            ['name' => 'width', 'type' => self::BIGINT, 'nullable' => true],
            ['name' => 'height', 'type' => self::BIGINT, 'nullable' => true],
            ['name' => 'created_at', 'type' => self::DATETIME, 'nullable' => false],
            ['name' => 'updated_at', 'type' => self::DATETIME, 'nullable' => false],
        ];
    }
}
