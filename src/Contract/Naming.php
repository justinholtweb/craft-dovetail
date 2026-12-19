<?php

namespace JustinHoltWeb\Dovetail\Contract;

/**
 * Turns Craft handles into table, column and type names that every target accepts.
 */
final class Naming
{
    /** MySQL's identifier limit, which is also the tightest of the databases Craft runs on. */
    public const MAX_IDENTIFIER = 64;

    /** Columns every published entry table has; a field whose column would collide gets a prefix. */
    public const BASE_COLUMNS = [
        'id', 'element_id', 'site_id', 'site', 'uid', 'status', 'title', 'slug', 'uri', 'url',
        'post_date', 'expiry_date', 'author_ids', 'parent_id', 'level', 'position',
        'created_at', 'updated_at',
    ];

    /** Columns of the shared asset table. */
    public const ASSET_COLUMNS = [
        'id', 'element_id', 'site_id', 'site', 'uid', 'volume', 'folder', 'filename', 'kind', 'title',
        'alt', 'url', 'mime_type', 'size', 'width', 'height', 'created_at', 'updated_at',
    ];

    /**
     * `featuredImage` → `featured_image`, `SEO title` → `seo_title`, `3d` → `f_3d`.
     */
    public static function snake(string $value): string
    {
        $value = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $value) ?? $value;
        $value = preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1_$2', $value) ?? $value;
        $value = strtolower($value);
        $value = preg_replace('/[^a-z0-9]+/', '_', $value) ?? $value;
        $value = trim($value, '_');

        if ($value === '') {
            return 'field';
        }

        if (ctype_digit($value[0])) {
            $value = 'f_' . $value;
        }

        return $value;
    }

    /**
     * `blog` + `article` → `BlogArticle`; `news_item` → `NewsItem`; `3d` → `T3d`.
     */
    public static function pascal(string ...$parts): string
    {
        $out = '';
        foreach ($parts as $part) {
            foreach (explode('_', self::snake($part)) as $word) {
                $out .= ucfirst($word);
            }
        }

        if ($out === '' || ctype_digit($out[0])) {
            $out = 'T' . $out;
        }

        return $out;
    }

    /** A field's column in an entry table, kept clear of the columns Dovetail writes itself. */
    public static function column(string $handle, array $reserved = self::BASE_COLUMNS): string
    {
        $column = self::snake($handle);

        if (in_array($column, $reserved, true)) {
            $column = 'field_' . $column;
        }

        return self::fit($column);
    }

    /**
     * `dovetail_blog_article`, or `dovetail_news` when the entry type is named after its section.
     */
    public static function table(string $section, string $entryType, string $prefix = ''): string
    {
        $section = self::snake($section);
        $entryType = self::snake($entryType);

        $name = $section === $entryType ? "dovetail_{$section}" : "dovetail_{$section}_{$entryType}";

        return self::fit($name, self::MAX_IDENTIFIER - strlen($prefix));
    }

    /** The struct name of a section's entry type. */
    public static function entryStruct(string $section, string $entryType): string
    {
        return self::snake($section) === self::snake($entryType)
            ? self::pascal($section)
            : self::pascal($section, $entryType);
    }

    /**
     * Shortens an identifier past the limit, keeping it unique with a hash of the whole.
     */
    public static function fit(string $name, int $max = self::MAX_IDENTIFIER): string
    {
        if (strlen($name) <= $max) {
            return $name;
        }

        $hash = substr(hash('crc32b', $name), 0, 6);

        return rtrim(substr($name, 0, $max - 7), '_') . '_' . $hash;
    }

    /**
     * Picks `$name`, or `$name2`, `$name3`… if it's taken, and records the choice.
     *
     * @param array<string, true> $taken
     */
    public static function unique(string $name, array &$taken): string
    {
        $candidate = $name;
        $n = 2;
        while (isset($taken[strtolower($candidate)])) {
            $candidate = $name . $n++;
        }
        $taken[strtolower($candidate)] = true;

        return $candidate;
    }
}
