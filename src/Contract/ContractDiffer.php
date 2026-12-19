<?php

namespace JustinHoltWeb\Dovetail\Contract;

/**
 * Compares a published contract with a newer one and says what each difference does to code
 * generated from the old one.
 *
 * Archie's differ answers "what would apply change?"; this one answers "what breaks?", so it
 * grades every difference instead of listing attribute paths.
 */
final class ContractDiffer
{
    /**
     * @return list<Change>
     */
    public static function compare(Contract $old, Contract $new): array
    {
        $changes = [];

        if ($old->tablePrefix !== $new->tablePrefix && $old->types !== []) {
            $changes[] = new Change(
                Change::BREAKING,
                '*',
                null,
                sprintf('The database table prefix changed from “%s” to “%s”.', $old->tablePrefix, $new->tablePrefix),
                true,
            );
        }

        foreach ($new->types as $key => $type) {
            $before = $old->type($key);

            if ($before === null) {
                $changes[] = new Change(
                    Change::ADDITIVE,
                    $key,
                    null,
                    $type->hasTable()
                        ? sprintf('New type %s, published to `%s`.', $type->name, $type->table)
                        : sprintf('New block type %s.', $type->name),
                    $type->hasTable(),
                );
                continue;
            }

            array_push($changes, ...self::compareType($before, $type));
        }

        foreach ($old->types as $key => $type) {
            if ($new->type($key) === null) {
                $changes[] = new Change(
                    Change::BREAKING,
                    $key,
                    null,
                    $type->hasTable()
                        ? sprintf('Type %s is no longer published; `%s` will be dropped.', $type->name, $type->table)
                        : sprintf('Block type %s is gone.', $type->name),
                    $type->hasTable(),
                );
            }
        }

        return $changes;
    }

    /**
     * @return list<Change>
     */
    private static function compareType(TypeDef $old, TypeDef $new): array
    {
        $changes = [];
        $key = $new->key;
        $rebuild = $new->hasTable() && TableSchema::signature($old) !== TableSchema::signature($new);

        if ($old->name !== $new->name) {
            $changes[] = new Change(Change::BREAKING, $key, null, sprintf('Renamed from %s to %s.', $old->name, $new->name));
        }

        if ($old->table !== $new->table) {
            $changes[] = new Change(
                Change::BREAKING,
                $key,
                null,
                sprintf('Table moves from `%s` to `%s`.', $old->table, $new->table),
                true,
            );
        }

        if ($old->hasTitle !== $new->hasTitle) {
            $changes[] = new Change(
                Change::COSMETIC,
                $key,
                null,
                $new->hasTitle ? 'Entries now have a title field.' : 'Entries no longer have a title field; `title` will be generated.',
            );
        }

        foreach ($new->fields as $handle => $field) {
            $was = $old->field($handle);

            if ($was === null) {
                $changes[] = new Change(
                    Change::ADDITIVE,
                    $key,
                    $handle,
                    sprintf('New %s field `%s`.', $field->kind, $handle),
                    $new->hasTable(),
                );
                continue;
            }

            array_push($changes, ...self::compareField($key, $was, $field, $new->hasTable()));
        }

        foreach ($old->fields as $handle => $field) {
            if ($new->field($handle) === null) {
                $changes[] = new Change(
                    Change::BREAKING,
                    $key,
                    $handle,
                    sprintf('Field `%s` was removed.', $handle),
                    $new->hasTable(),
                );
            }
        }

        if ($rebuild && !array_filter($changes, static fn(Change $c) => $c->rebuildsTable)) {
            // Something about the columns moved that no single message above covered, such as
            // field order. It still means the table has to be rebuilt.
            $changes[] = new Change(Change::COSMETIC, $key, null, 'Column layout changed.', true);
        }

        return $changes;
    }

    /**
     * @return list<Change>
     */
    private static function compareField(string $type, FieldDef $old, FieldDef $new, bool $hasTable): array
    {
        $changes = [];
        $handle = $new->handle;

        if ($old->kind !== $new->kind) {
            $changes[] = new Change(
                Change::BREAKING,
                $type,
                $handle,
                sprintf('`%s` changes from %s to %s.', $handle, $old->kind, $new->kind),
                $hasTable,
            );
        }

        if ($old->column !== $new->column) {
            $changes[] = new Change(
                Change::BREAKING,
                $type,
                $handle,
                sprintf('`%s` moves from column `%s` to `%s`.', $handle, $old->column, $new->column),
                $hasTable,
            );
        }

        if ($old->target !== $new->target) {
            $changes[] = new Change(
                Change::BREAKING,
                $type,
                $handle,
                sprintf('`%s` now relates to %s instead of %s.', $handle, $new->target ?? 'nothing', $old->target ?? 'nothing'),
            );
        }

        if ($old->blockEnum !== $new->blockEnum && $old->kind === $new->kind) {
            $changes[] = new Change(
                Change::BREAKING,
                $type,
                $handle,
                sprintf('`%s`’s block type is renamed from %s to %s.', $handle, $old->blockEnum ?? '—', $new->blockEnum ?? '—'),
            );
        }

        foreach (array_diff($old->blocks, $new->blocks) as $gone) {
            $changes[] = new Change(Change::BREAKING, $type, $handle, sprintf('`%s` no longer allows %s blocks.', $handle, $gone));
        }

        foreach (array_diff($new->blocks, $old->blocks) as $added) {
            $changes[] = new Change(Change::ADDITIVE, $type, $handle, sprintf('`%s` now allows %s blocks.', $handle, $added));
        }

        if ($old->label !== $new->label || $old->instructions !== $new->instructions) {
            $changes[] = new Change(Change::COSMETIC, $type, $handle, sprintf('`%s`’s label or instructions changed.', $handle));
        }

        if ($old->required !== $new->required) {
            $changes[] = new Change(
                Change::COSMETIC,
                $type,
                $handle,
                sprintf('`%s` is %s required.', $handle, $new->required ? 'now' : 'no longer'),
            );
        }

        return $changes;
    }

    /**
     * Keys of the table types whose table must be dropped and rebuilt to publish `$new`.
     *
     * @return list<string>
     */
    public static function tablesToRebuild(Contract $old, Contract $new): array
    {
        $rebuild = [];
        $prefixChanged = $old->tablePrefix !== $new->tablePrefix;

        foreach ($new->tableTypes() as $key => $type) {
            $before = $old->type($key);
            if ($prefixChanged || $before === null || !$before->hasTable() || TableSchema::signature($before) !== TableSchema::signature($type)) {
                $rebuild[] = $key;
            }
        }

        return $rebuild;
    }

    /**
     * Full table names (with prefix) the old contract published that the new one doesn't use.
     *
     * @return list<string>
     */
    public static function tablesToDrop(Contract $old, Contract $new): array
    {
        $keep = [];
        foreach ($new->tableTypes() as $type) {
            $keep[] = $new->tableName($type);
        }

        $drop = [];
        foreach ($old->tableTypes() as $type) {
            $name = $old->tableName($type);
            if (!in_array($name, $keep, true)) {
                $drop[] = $name;
            }
        }

        return $drop;
    }

    /**
     * @param list<Change> $changes
     * @return array{breaking: int, additive: int, cosmetic: int}
     */
    public static function tally(array $changes): array
    {
        $tally = [Change::BREAKING => 0, Change::ADDITIVE => 0, Change::COSMETIC => 0];
        foreach ($changes as $change) {
            $tally[$change->severity]++;
        }

        return $tally;
    }
}
