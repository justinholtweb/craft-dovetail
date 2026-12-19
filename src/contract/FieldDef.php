<?php

namespace justinholtweb\dovetail\contract;

use InvalidArgumentException;

/**
 * One field of a contract type.
 *
 * `handle` is the key the field has in Craft: the field layout's handle, which can differ from the
 * global field's. `column` is where its value is published. On a table type that's the column name
 * (snake case, kept clear of Dovetail's own columns); on a block type it's the key inside the
 * block's JSON, which is the handle itself unless it collides with a block's own `type`, `id` or
 * `title` keys.
 */
final class FieldDef
{
    /**
     * @param list<string> $blocks For `blocks`: the contract keys of the block types it may hold.
     */
    public function __construct(
        public readonly string $handle,
        public readonly string $column,
        public readonly string $kind,
        public readonly string $label = '',
        public readonly string $craftType = '',
        public readonly bool $required = false,
        public readonly ?string $target = null,
        public readonly array $blocks = [],
        public readonly ?string $blockEnum = null,
        public readonly ?string $instructions = null,
    ) {
        if (!Kind::isValid($kind)) {
            throw new InvalidArgumentException("Unknown field kind “{$kind}” for “{$handle}”.");
        }
    }

    public function isNullable(): bool
    {
        return Kind::isNullable($this->kind);
    }

    public function toArray(): array
    {
        return array_filter([
            'handle' => $this->handle,
            'column' => $this->column,
            'kind' => $this->kind,
            'label' => $this->label,
            'craftType' => $this->craftType,
            'required' => $this->required,
            'target' => $this->target,
            'blocks' => $this->blocks,
            'blockEnum' => $this->blockEnum,
            'instructions' => $this->instructions,
        ], static fn($value) => $value !== null && $value !== [] && $value !== '' && $value !== false);
    }

    public static function fromArray(array $data): self
    {
        return new self(
            handle: (string)$data['handle'],
            column: (string)($data['column'] ?? $data['handle']),
            kind: (string)$data['kind'],
            label: (string)($data['label'] ?? ''),
            craftType: (string)($data['craftType'] ?? ''),
            required: (bool)($data['required'] ?? false),
            target: isset($data['target']) ? (string)$data['target'] : null,
            blocks: array_values(array_map('strval', $data['blocks'] ?? [])),
            blockEnum: isset($data['blockEnum']) ? (string)$data['blockEnum'] : null,
            instructions: isset($data['instructions']) ? (string)$data['instructions'] : null,
        );
    }
}
