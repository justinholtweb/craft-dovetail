<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Services;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Data\ColorData;
use CraftCms\Cms\Field\Data\LinkData;
use CraftCms\Cms\Field\Data\MarkdownData;
use CraftCms\Cms\Field\Data\MultiOptionsFieldData;
use CraftCms\Cms\Field\Data\OptionData;
use CraftCms\Cms\Field\Table;
use CraftCms\Cms\Support\Facades\Elements;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Dovetail\Contract\Contract;
use JustinHoltWeb\Dovetail\Contract\FieldDef;
use JustinHoltWeb\Dovetail\Contract\Kind;
use JustinHoltWeb\Dovetail\Contract\TypeDef;
use JustinHoltWeb\Dovetail\Support\ValueHelper;
use Money\Money;
use Throwable;

/**
 * Turns an entry or asset into the row its published table holds.
 *
 * Projection is driven by the published contract, not the live field layout: a field added in
 * Craft since the last publish isn't written until the contract is published again, and a field
 * since removed reads as empty. That is what keeps the tables matching the generated types.
 *
 * Rows come back with PHP values: dates as DateTimeImmutable (UTC) and JSON columns as arrays.
 * The table and JSON writers encode them for their own targets.
 */
class Projector
{
    /** Statuses that are published. Disabled entries, drafts and revisions never are. */
    public const array PUBLISHED_STATUSES = [Entry::STATUS_LIVE, Entry::STATUS_PENDING, Entry::STATUS_EXPIRED];

    private const int MAX_DEPTH = 8;

    public function isPublishable(Entry $entry): bool
    {
        return ! $entry->getIsDraft()
            && ! $entry->getIsRevision()
            && in_array($entry->getStatus(), self::PUBLISHED_STATUSES, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function entryRow(Contract $contract, TypeDef $type, Entry $entry): array
    {
        $row = [
            'element_id' => (int) $entry->id,
            'site_id' => (int) $entry->siteId,
            'site' => (string) $entry->getSite()->handle,
            'uid' => (string) $entry->uid,
            'status' => (string) $entry->getStatus(),
            'title' => $this->text($entry->title),
            'slug' => $this->text($entry->slug),
            'uri' => $this->text($entry->uri),
            'url' => $this->text($entry->getUrl()),
            'post_date' => $this->utc($entry->postDate),
            'expiry_date' => $this->utc($entry->expiryDate),
            'author_ids' => array_map('intval', $entry->getAuthorIds()),
            'parent_id' => $entry->getParentId(),
            'level' => $entry->level,
            'position' => $entry->lft,
            'created_at' => $this->utc($entry->dateCreated) ?? $this->now(),
            'updated_at' => $this->utc($entry->dateUpdated) ?? $this->now(),
        ];

        foreach ($type->fields as $field) {
            $row[$field->column] = $this->fieldValue($contract, $field, $entry, 0, false);
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    public function assetRow(Asset $asset): array
    {
        $folder = null;
        try {
            $folder = $asset->getFolder()->path ?: null;
        } catch (Throwable) {
        }

        $url = null;
        try {
            $url = $asset->getUrl();
        } catch (Throwable) {
        }

        return [
            'element_id' => (int) $asset->id,
            'site_id' => (int) $asset->siteId,
            'site' => (string) $asset->getSite()->handle,
            'uid' => (string) $asset->uid,
            'volume' => (string) $asset->getVolume()->handle,
            'folder' => $folder !== null ? rtrim($folder, '/') : null,
            'filename' => $asset->getFilename(),
            'kind' => (string) $asset->kind,
            'title' => $this->text($asset->title),
            'alt' => $this->text($asset->alt),
            'url' => $this->text($url),
            'mime_type' => $this->text($asset->getMimeType()),
            'size' => $asset->size,
            'width' => $asset->getWidth(),
            'height' => $asset->getHeight(),
            'created_at' => $this->utc($asset->dateCreated) ?? $this->now(),
            'updated_at' => $this->utc($asset->dateUpdated) ?? $this->now(),
        ];
    }

    /**
     * Reads one field as its contract kind.
     *
     * @param  bool  $nested  Inside a block, where dates travel as ISO 8601 strings.
     */
    private function fieldValue(Contract $contract, FieldDef $field, ElementInterface $element, int $depth, bool $nested): mixed
    {
        try {
            $value = $element->getFieldValue($field->handle);
        } catch (Throwable) {
            // The field left the layout after the contract was published.
            return $this->emptyValue($field->kind);
        }

        try {
            $out = $this->coerce($contract, $field, $value, $element, $depth);
        } catch (Throwable $e) {
            Log::warning(sprintf(
                'Dovetail couldn’t read “%s” on element %s as %s: %s',
                $field->handle,
                $element->id,
                $field->kind,
                $e->getMessage(),
            ));

            return $this->emptyValue($field->kind);
        }

        if ($nested && $out instanceof DateTimeInterface) {
            return $out->format(DateTimeInterface::ATOM);
        }

        return $out;
    }

    private function coerce(Contract $contract, FieldDef $field, mixed $value, ElementInterface $element, int $depth): mixed
    {
        return match ($field->kind) {
            Kind::TEXT => $this->text($value),
            Kind::RICH_TEXT => $this->richText($value, $element),
            Kind::INTEGER => is_numeric($value) ? (int) round((float) $value) : null,
            Kind::FLOAT => is_numeric($value) ? (float) $value : null,
            Kind::BOOLEAN => (bool) $value,
            Kind::DATE => $value instanceof DateTimeInterface ? $this->utc($value) : null,
            Kind::OPTION => $this->option($value),
            Kind::OPTIONS => $this->options($value),
            Kind::COLOR => $value instanceof ColorData ? $value->getHex() : $this->text($value),
            Kind::RELATION => array_map(static fn (ElementInterface $e) => (int) $e->id, $this->elements($value, true)),
            Kind::BLOCKS => $this->blocks($contract, $field, $value, $depth),
            Kind::TABLE => $this->table($field, $value, $element),
            Kind::LINK => $this->link($value),
            Kind::MONEY => $this->money($value),
            default => $this->json($field, $value, $element),
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function blocks(Contract $contract, FieldDef $field, mixed $value, int $depth): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return [];
        }

        $blocks = [];

        foreach ($this->elements($value, false) as $block) {
            if (! $block->enabled || ! $block->getEnabledForSite()) {
                continue;
            }

            $type = $this->blockTypeFor($contract, $field, $block);
            $handle = $type !== null ? (string) $type->entryType : ($block instanceof Entry ? (string) $block->getType()->handle : 'unknown');

            $data = [
                'type' => $handle,
                'id' => (int) $block->id,
                'title' => $this->text($block->title ?? null),
            ];

            if ($type !== null) {
                foreach ($type->fields as $inner) {
                    $data[$inner->column] = $this->fieldValue($contract, $inner, $block, $depth + 1, true);
                }
            }

            $blocks[] = $data;
        }

        return $blocks;
    }

    private function blockTypeFor(Contract $contract, FieldDef $field, ElementInterface $block): ?TypeDef
    {
        foreach ($field->blocks as $key) {
            $type = $contract->type($key);
            if ($type === null) {
                continue;
            }

            // A content block's single type, or the Matrix entry type matching this block.
            if (str_starts_with($key, 'content:')) {
                return $type;
            }

            if ($block instanceof Entry && $block->getType()->handle === $type->entryType) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Field values that point at elements arrive as queries, collections, single elements or
     * arrays. Relations keep only what a public reader should see; blocks keep everything and are
     * filtered by the caller.
     *
     * @return list<ElementInterface>
     */
    private function elements(mixed $value, bool $relation): array
    {
        if ($value instanceof ElementQueryInterface) {
            $query = clone $value;
            if (! $relation) {
                $query->status(null);
            }

            return array_values($query->all());
        }

        if ($value instanceof Collection) {
            $value = $value->all();
        }

        if ($value instanceof ElementInterface) {
            return [$value];
        }

        if (is_iterable($value)) {
            $out = [];
            foreach ($value as $item) {
                if ($item instanceof ElementInterface) {
                    $out[] = $item;
                }
            }

            return $out;
        }

        return [];
    }

    private function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_object($value) && ! method_exists($value, '__toString')) {
            return null;
        }

        $string = is_scalar($value) || is_object($value) ? (string) $value : null;

        return $string === '' ? null : $string;
    }

    /**
     * Rich text with Craft's reference tags (`{entry:12:url}`) resolved, so the HTML reads the
     * same outside Craft. Markdown is rendered.
     */
    private function richText(mixed $value, ElementInterface $element): ?string
    {
        if ($value instanceof MarkdownData) {
            $value = $value->getHtml();
        } elseif ($value instanceof Htmlable && ! method_exists($value, '__toString')) {
            $value = $value->toHtml();
        }

        $html = $this->text($value);

        if ($html === null || ! str_contains($html, '{')) {
            return $html;
        }

        try {
            return Elements::parseRefs($html, $element->siteId);
        } catch (Throwable) {
            return $html;
        }
    }

    private function option(mixed $value): ?string
    {
        if ($value instanceof OptionData) {
            return $value->value === null || $value->value === '' ? null : $value->value;
        }

        return $this->text($value);
    }

    /**
     * @return list<string>
     */
    private function options(mixed $value): array
    {
        if ($value instanceof MultiOptionsFieldData) {
            $values = [];
            foreach ($value as $option) {
                if ($option->selected && $option->value !== null && $option->value !== '') {
                    $values[] = $option->value;
                }
            }

            return $values;
        }

        if (is_iterable($value)) {
            $values = [];
            foreach ($value as $item) {
                $item = $item instanceof OptionData ? $item->value : $item;
                if (is_scalar($item) && $item !== '') {
                    $values[] = (string) $item;
                }
            }

            return $values;
        }

        $single = $this->option($value);

        return $single === null ? [] : [$single];
    }

    /**
     * Rows keyed by the table's column handles. Craft also keeps `col1`-style keys; those are
     * dropped.
     *
     * @return list<array<string, mixed>>
     */
    private function table(FieldDef $field, mixed $value, ElementInterface $element): array
    {
        if (! is_iterable($value)) {
            return [];
        }

        $handles = [];
        $craftField = $element->getFieldLayout()?->getFieldByHandle($field->handle);
        if ($craftField instanceof Table) {
            foreach ($craftField->columns as $column) {
                if (! empty($column['handle'])) {
                    $handles[] = (string) $column['handle'];
                }
            }
        }

        $rows = [];
        foreach ($value as $row) {
            if (! is_array($row)) {
                continue;
            }

            $out = [];
            foreach ($row as $key => $cell) {
                if ($handles !== [] ? in_array($key, $handles, true) : ! preg_match('/^col\d+$/', (string) $key)) {
                    $out[(string) $key] = $cell instanceof DateTimeInterface
                        ? $this->utc($cell)?->format(DateTimeInterface::ATOM)
                        : ValueHelper::jsonSafe($cell);
                }
            }
            $rows[] = $out;
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function link(mixed $value): ?array
    {
        if (! $value instanceof LinkData) {
            return null;
        }

        $element = null;
        try {
            $element = $value->getElement();
        } catch (Throwable) {
        }

        return [
            'type' => $value->getType(),
            'value' => $value->getValue(),
            'url' => $value->getUrl(false) ?: null,
            'label' => $value->getLabel(),
            'target' => $value->target,
            'elementId' => $element?->id !== null ? (int) $element->id : null,
        ];
    }

    /**
     * @return array{amount: string, currency: string}|null
     */
    private function money(mixed $value): ?array
    {
        if (! $value instanceof Money) {
            return null;
        }

        return [
            'amount' => $value->getAmount(),
            'currency' => $value->getCurrency()->getCode(),
        ];
    }

    private function json(FieldDef $field, mixed $value, ElementInterface $element): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof ElementQueryInterface || $value instanceof Collection) {
            // Addresses and other element-valued fields: their elements' own attributes and
            // fields, as plain data.
            return array_map(
                static fn (ElementInterface $e) => ValueHelper::jsonSafe(['id' => $e->id] + $e->toArray()),
                $this->elements($value, false),
            );
        }

        $craftField = $element->getFieldLayout()?->getFieldByHandle($field->handle);
        if ($craftField !== null) {
            return ValueHelper::jsonSafe($craftField->serializeValue($value, $element));
        }

        return ValueHelper::jsonSafe($value);
    }

    private function emptyValue(string $kind): mixed
    {
        return match ($kind) {
            Kind::BOOLEAN => false,
            Kind::OPTIONS, Kind::RELATION, Kind::BLOCKS, Kind::TABLE => [],
            default => null,
        };
    }

    private function utc(?DateTimeInterface $date): ?DateTimeImmutable
    {
        if ($date === null) {
            return null;
        }

        return DateTimeImmutable::createFromInterface($date)->setTimezone(new DateTimeZone('UTC'));
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
