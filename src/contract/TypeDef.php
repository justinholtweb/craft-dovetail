<?php

namespace justinholtweb\dovetail\contract;

use InvalidArgumentException;

/**
 * One type in a contract: a section's entry type, a block type nested in a Matrix field, or the
 * shared asset type.
 *
 * Entry and asset types own a table; block types live inside their owner's JSON and own none.
 */
final class TypeDef
{
    public const ROLE_ENTRY = 'entry';
    public const ROLE_BLOCK = 'block';
    public const ROLE_ASSET = 'asset';

    /**
     * @param array<string, FieldDef> $fields Keyed by handle, in layout order.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $role,
        public readonly string $name,
        public readonly ?string $table,
        public readonly string $label = '',
        public readonly ?string $section = null,
        public readonly ?string $sectionType = null,
        public readonly ?string $entryType = null,
        public readonly bool $hasTitle = true,
        public readonly array $fields = [],
    ) {
        if (!in_array($role, [self::ROLE_ENTRY, self::ROLE_BLOCK, self::ROLE_ASSET], true)) {
            throw new InvalidArgumentException("Unknown type role “{$role}”.");
        }

        if ($role === self::ROLE_BLOCK && $table !== null) {
            throw new InvalidArgumentException("Block type “{$key}” can’t have a table.");
        }

        if ($role !== self::ROLE_BLOCK && $table === null) {
            throw new InvalidArgumentException("Type “{$key}” needs a table.");
        }
    }

    public function hasTable(): bool
    {
        return $this->table !== null;
    }

    public function field(string $handle): ?FieldDef
    {
        return $this->fields[$handle] ?? null;
    }

    public function toArray(): array
    {
        return array_filter([
            'key' => $this->key,
            'role' => $this->role,
            'name' => $this->name,
            'table' => $this->table,
            'label' => $this->label,
            'section' => $this->section,
            'sectionType' => $this->sectionType,
            'entryType' => $this->entryType,
            'hasTitle' => $this->hasTitle,
            'fields' => array_values(array_map(static fn(FieldDef $f) => $f->toArray(), $this->fields)),
        ], static fn($value) => $value !== null && $value !== '');
    }

    public static function fromArray(array $data): self
    {
        $fields = [];
        foreach ($data['fields'] ?? [] as $field) {
            $def = FieldDef::fromArray($field);
            $fields[$def->handle] = $def;
        }

        return new self(
            key: (string)$data['key'],
            role: (string)$data['role'],
            name: (string)$data['name'],
            table: isset($data['table']) ? (string)$data['table'] : null,
            label: (string)($data['label'] ?? ''),
            section: isset($data['section']) ? (string)$data['section'] : null,
            sectionType: isset($data['sectionType']) ? (string)$data['sectionType'] : null,
            entryType: isset($data['entryType']) ? (string)$data['entryType'] : null,
            hasTitle: (bool)($data['hasTitle'] ?? true),
            fields: $fields,
        );
    }
}
