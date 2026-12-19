<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Services;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\Assets as AssetsField;
use CraftCms\Cms\Field\BaseOptionsField;
use CraftCms\Cms\Field\BaseRelationField;
use CraftCms\Cms\Field\Checkboxes;
use CraftCms\Cms\Field\Color;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Date;
use CraftCms\Cms\Field\Email;
use CraftCms\Cms\Field\Entries as EntriesField;
use CraftCms\Cms\Field\Lightswitch;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\Markdown;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Money;
use CraftCms\Cms\Field\MultiSelect;
use CraftCms\Cms\Field\Number;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\Range;
use CraftCms\Cms\Field\Table;
use CraftCms\Cms\Field\Time;
use CraftCms\Cms\Field\Users;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\HtmlField\HtmlField;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Dovetail\Contract\Contract;
use JustinHoltWeb\Dovetail\Contract\FieldDef;
use JustinHoltWeb\Dovetail\Contract\Kind;
use JustinHoltWeb\Dovetail\Contract\Naming;
use JustinHoltWeb\Dovetail\Contract\TypeDef;
use JustinHoltWeb\Dovetail\Events\RegisterFieldKinds;

/**
 * Reads the live content model and describes it as a contract.
 *
 * Archie reads the same sections, entry types and layouts to write a blueprint; this reads them
 * to decide what each field looks like to a typed language, and nothing else.
 */
class ContractBuilder
{
    /** Matrix fields nested deeper than this are published as plain JSON. */
    private const int MAX_DEPTH = 8;

    /** @var array<string, TypeDef> */
    private array $types = [];

    /** @var array<string, true> */
    private array $names = [];

    /** @var array<string, string>|null Field class => kind, from the event. */
    private ?array $registeredKinds = null;

    /**
     * @param  list<string>|null  $sectionHandles  Sections to publish; null for all of them.
     */
    public function build(?array $sectionHandles = null, bool $assets = true): Contract
    {
        $this->types = [];
        $this->names = ['dovetailmeta' => true, 'link' => true, 'money' => true];

        if ($assets) {
            $this->types[Contract::ASSET_KEY] = new TypeDef(
                key: Contract::ASSET_KEY,
                role: TypeDef::ROLE_ASSET,
                name: Naming::unique('Asset', $this->names),
                table: 'dovetail_assets',
                label: 'Assets',
            );
        }

        $prefix = (string) DB::connection()->getTablePrefix();

        /** @var list<Section> $sections */
        $sections = Sections::getAllSections()->all();
        usort($sections, static fn (Section $a, Section $b) => strcmp((string) $a->handle, (string) $b->handle));

        // Entry types first, so their struct names win over block types that share a handle.
        $pending = [];
        foreach ($sections as $section) {
            if ($sectionHandles !== null && ! in_array($section->handle, $sectionHandles, true)) {
                continue;
            }

            foreach ($section->getEntryTypes() as $entryType) {
                $key = Contract::entryKey((string) $section->handle, (string) $entryType->handle);
                $name = Naming::unique(Naming::entryStruct((string) $section->handle, (string) $entryType->handle), $this->names);
                $pending[] = [$key, $name, $section, $entryType];
            }
        }

        foreach ($pending as [$key, $name, $section, $entryType]) {
            /** @var Section $section */
            /** @var EntryType $entryType */
            $this->types[$key] = new TypeDef(
                key: $key,
                role: TypeDef::ROLE_ENTRY,
                name: $name,
                table: Naming::table((string) $section->handle, (string) $entryType->handle, $prefix),
                label: count($section->getEntryTypes()) > 1 ? "{$section->name}: {$entryType->name}" : (string) $section->name,
                section: $section->handle,
                sectionType: $section->type?->value,
                entryType: $entryType->handle,
                hasTitle: $entryType->hasTitleField,
                fields: $this->fields($entryType->getFieldLayout(), $name, Naming::BASE_COLUMNS, 0),
            );
        }

        // Block types were added as they were found; put them after the table types.
        $ordered = array_filter($this->types, static fn (TypeDef $t) => $t->hasTable())
            + array_filter($this->types, static fn (TypeDef $t) => ! $t->hasTable());

        return new Contract($ordered, $prefix, Cms::VERSION);
    }

    /**
     * @param  list<string>  $reserved  Columns the owner already uses.
     * @return array<string, FieldDef>
     */
    private function fields(FieldLayout $layout, string $ownerName, array $reserved, int $depth): array
    {
        $fields = [];
        $columns = array_fill_keys($reserved, true);

        foreach ($layout->getCustomFields() as $field) {
            $def = $this->field($field, $ownerName, $depth, $columns, $reserved === []);
            $fields[$def->handle] = $def;
        }

        return $fields;
    }

    /**
     * @param  array<string, true>  $columns  Taken so far; updated.
     */
    private function field(FieldInterface $field, string $ownerName, int $depth, array &$columns, bool $inBlock): FieldDef
    {
        $kind = $this->kindFor($field);
        $handle = (string) $field->handle;

        if ($inBlock) {
            // Inside a block the key is the handle itself, unless it collides with one of the
            // keys every block carries.
            $column = in_array($handle, ['type', 'id', 'title'], true) ? 'field'.ucfirst($handle) : $handle;
            $column = Naming::unique($column, $columns);
        } else {
            $column = Naming::unique(Naming::column($handle, array_keys($columns)), $columns);
        }

        $blocks = [];
        $blockEnum = null;

        if ($kind === Kind::BLOCKS) {
            if ($depth >= self::MAX_DEPTH) {
                $kind = Kind::JSON;
            } else {
                $blockEnum = Naming::unique($ownerName.Naming::pascal($handle), $this->names);
                $blocks = $this->blockTypes($field, $depth + 1);
            }
        }

        return new FieldDef(
            handle: $handle,
            column: $column,
            kind: $kind,
            label: (string) $field->name,
            craftType: $field::class,
            required: $field->layoutElement !== null && $field->layoutElement->required,
            target: $kind === Kind::RELATION ? $this->targetFor($field) : null,
            blocks: $blocks,
            blockEnum: $blockEnum,
            instructions: $field->instructions ?: null,
        );
    }

    /**
     * Registers the block types a Matrix or content block field can hold, and returns their keys.
     *
     * @return list<string>
     */
    private function blockTypes(FieldInterface $field, int $depth): array
    {
        if ($field instanceof ContentBlock) {
            $key = 'content:'.$field->uid;
            if (! isset($this->types[$key])) {
                $name = Naming::unique(Naming::pascal((string) $field->handle).'Content', $this->names);
                // Reserve the key before descending, so a layout that refers back to itself stops.
                $this->types[$key] = new TypeDef($key, TypeDef::ROLE_BLOCK, $name, null, (string) $field->name, entryType: $field->handle);
                $this->types[$key] = new TypeDef(
                    key: $key,
                    role: TypeDef::ROLE_BLOCK,
                    name: $name,
                    table: null,
                    label: (string) $field->name,
                    entryType: $field->handle,
                    hasTitle: false,
                    fields: $this->fields($field->getFieldLayout(), $name, [], $depth),
                );
            }

            return [$key];
        }

        if (! $field instanceof Matrix) {
            return [];
        }

        $keys = [];
        foreach ($field->getEntryTypes() as $entryType) {
            $key = Contract::blockKey((string) $entryType->handle);
            $keys[] = $key;

            if (isset($this->types[$key])) {
                continue;
            }

            $base = Naming::pascal((string) $entryType->handle);
            $name = Naming::unique(str_ends_with($base, 'Block') ? $base : $base.'Block', $this->names);
            $this->types[$key] = new TypeDef($key, TypeDef::ROLE_BLOCK, $name, null, (string) $entryType->name, entryType: $entryType->handle);
            $this->types[$key] = new TypeDef(
                key: $key,
                role: TypeDef::ROLE_BLOCK,
                name: $name,
                table: null,
                label: (string) $entryType->name,
                entryType: $entryType->handle,
                hasTitle: $entryType->hasTitleField,
                fields: $this->fields($entryType->getFieldLayout(), $name, [], $depth),
            );
        }

        return $keys;
    }

    /**
     * The kind a field publishes as. Plugins can claim their own field types through the
     * {@see RegisterFieldKinds} event; anything unrecognised is published as JSON.
     */
    public function kindFor(FieldInterface $field): string
    {
        foreach ($this->registeredKinds() as $class => $kind) {
            if ($field instanceof $class && Kind::isValid($kind)) {
                return $kind;
            }
        }

        return match (true) {
            $field instanceof Matrix, $field instanceof ContentBlock => Kind::BLOCKS,
            $field instanceof BaseRelationField => Kind::RELATION,
            $field instanceof Table => Kind::TABLE,
            $field instanceof Lightswitch => Kind::BOOLEAN,
            $field instanceof Number => $field->decimals > 0 ? Kind::FLOAT : Kind::INTEGER,
            $field instanceof Range => Kind::INTEGER,
            $field instanceof Money => Kind::MONEY,
            $field instanceof Color => Kind::COLOR,
            $field instanceof Date, $field instanceof Time => Kind::DATE,
            $field instanceof Checkboxes, $field instanceof MultiSelect => Kind::OPTIONS,
            $field instanceof BaseOptionsField => Kind::OPTION,
            $field instanceof Link => Kind::LINK,
            $field instanceof PlainText, $field instanceof Email => Kind::TEXT,
            // Markdown is published rendered, so `richText` always means HTML.
            $field instanceof Markdown => Kind::RICH_TEXT,
            $field instanceof Addresses => Kind::JSON,
            $this->isRichText($field) => Kind::RICH_TEXT,
            default => Kind::JSON,
        };
    }

    /**
     * Craft 6 has no Categories or Tags fields; their kinds stay in the contract vocabulary so a
     * contract published on Craft 5 still reads.
     */
    private function targetFor(FieldInterface $field): string
    {
        return match (true) {
            $field instanceof EntriesField => Kind::TARGET_ENTRIES,
            $field instanceof AssetsField => Kind::TARGET_ASSETS,
            $field instanceof Users => Kind::TARGET_USERS,
            default => Kind::TARGET_ELEMENTS,
        };
    }

    /**
     * Rich text is anything built on craftcms/html-field: CKEditor and its forks.
     */
    public function isRichText(FieldInterface $field): bool
    {
        return class_exists(HtmlField::class) && $field instanceof HtmlField;
    }

    /**
     * @return array<string, string>
     */
    private function registeredKinds(): array
    {
        if ($this->registeredKinds === null) {
            $event = new RegisterFieldKinds;
            event($event);
            $this->registeredKinds = $event->kinds;
        }

        return $this->registeredKinds;
    }
}
