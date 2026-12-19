<?php

namespace justinholtweb\dovetail\contract;

use InvalidArgumentException;
use JsonException;

/**
 * A snapshot of the parts of a Craft content model that Dovetail publishes.
 *
 * The published contract is the lock file: generated code and the read-only tables are both built
 * from it, never from the live model. When the live model moves on, the two are compared and the
 * difference is shown until someone publishes again, so a consumer's types can't silently
 * disagree with the data it reads.
 */
final class Contract
{
    /** Bumped when the shape of a contract document changes. */
    public const FORMAT = 1;

    /**
     * @param array<string, TypeDef> $types Keyed by type key.
     */
    public function __construct(
        public readonly array $types,
        public readonly string $tablePrefix = '',
        public readonly string $craftVersion = '',
        public readonly ?string $publishedAt = null,
    ) {
        foreach ($types as $key => $type) {
            if ($key !== $type->key) {
                throw new InvalidArgumentException("Type keyed “{$key}” calls itself “{$type->key}”.");
            }
        }
    }

    public function type(string $key): ?TypeDef
    {
        return $this->types[$key] ?? null;
    }

    /**
     * @return array<string, TypeDef>
     */
    public function tableTypes(): array
    {
        return array_filter($this->types, static fn(TypeDef $t) => $t->hasTable());
    }

    /**
     * @return array<string, TypeDef>
     */
    public function entryTypes(): array
    {
        return array_filter($this->types, static fn(TypeDef $t) => $t->role === TypeDef::ROLE_ENTRY);
    }

    /**
     * @return array<string, TypeDef>
     */
    public function blockTypes(): array
    {
        return array_filter($this->types, static fn(TypeDef $t) => $t->role === TypeDef::ROLE_BLOCK);
    }

    public function assetType(): ?TypeDef
    {
        foreach ($this->types as $type) {
            if ($type->role === TypeDef::ROLE_ASSET) {
                return $type;
            }
        }

        return null;
    }

    /** The entry types published for a section and entry type handle. */
    public function typeFor(string $section, string $entryType): ?TypeDef
    {
        return $this->types[self::entryKey($section, $entryType)] ?? null;
    }

    public static function entryKey(string $section, string $entryType): string
    {
        return "{$section}.{$entryType}";
    }

    public static function blockKey(string $entryType): string
    {
        return "block:{$entryType}";
    }

    public const ASSET_KEY = 'assets';

    /** The full table name a consumer queries, prefix included. */
    public function tableName(TypeDef $type): ?string
    {
        return $type->table === null ? null : $this->tablePrefix . $type->table;
    }

    /**
     * A fingerprint of everything generated code depends on. Labels and instructions are left out:
     * they reach doc comments only, so changing one shouldn't make a deployed app look stale. The
     * Craft field class is left out too.
     */
    public function hash(): string
    {
        $types = [];
        foreach ($this->types as $key => $type) {
            $data = $type->toArray();
            unset($data['label']);
            foreach ($data['fields'] as &$field) {
                // The Craft field class is provenance only: no generator reads it. Leaving it in
                // would change the hash on a Craft 5 → 6 upgrade (every class is renamed) or a
                // field type swap that keeps the kind, with nothing a reader sees changed.
                unset($field['label'], $field['instructions'], $field['craftType']);
            }
            unset($field);
            $types[$key] = $data;
        }
        ksort($types);

        return hash('sha256', json_encode([
            'format' => self::FORMAT,
            'prefix' => $this->tablePrefix,
            'types' => $types,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function shortHash(): string
    {
        return substr($this->hash(), 0, 12);
    }

    public function withPublishedAt(string $publishedAt): self
    {
        return new self($this->types, $this->tablePrefix, $this->craftVersion, $publishedAt);
    }

    public function toArray(): array
    {
        return array_filter([
            'dovetail' => self::FORMAT,
            'hash' => $this->hash(),
            'craftVersion' => $this->craftVersion,
            'publishedAt' => $this->publishedAt,
            'tablePrefix' => $this->tablePrefix,
            'types' => array_values(array_map(static fn(TypeDef $t) => $t->toArray(), $this->types)),
        ], static fn($value) => $value !== null);
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    public static function fromArray(array $data): self
    {
        $format = (int)($data['dovetail'] ?? 0);
        if ($format !== self::FORMAT) {
            throw new InvalidArgumentException("This contract is format {$format}; Dovetail reads format " . self::FORMAT . '.');
        }

        $types = [];
        foreach ($data['types'] ?? [] as $type) {
            $def = TypeDef::fromArray($type);
            $types[$def->key] = $def;
        }

        return new self(
            types: $types,
            tablePrefix: (string)($data['tablePrefix'] ?? ''),
            craftVersion: (string)($data['craftVersion'] ?? ''),
            publishedAt: isset($data['publishedAt']) ? (string)$data['publishedAt'] : null,
        );
    }

    /**
     * @throws JsonException
     */
    public static function fromJson(string $json): self
    {
        return self::fromArray(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
    }

    public static function empty(string $tablePrefix = ''): self
    {
        return new self([], $tablePrefix);
    }
}
