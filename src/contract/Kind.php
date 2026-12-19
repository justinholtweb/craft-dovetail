<?php

namespace justinholtweb\dovetail\contract;

/**
 * The value shapes a contract field can have.
 *
 * A kind is Dovetail's own vocabulary, borrowed from Archive's export format and narrowed to
 * what a typed language can hold. It says how a field is stored in a published table and what
 * type a generator gives it; the Craft field class is kept beside it only for provenance.
 *
 * This class must not touch Craft: it is shared byte for byte (bar the namespace) between the
 * Craft 5 and Craft 6 lines, and the unit tests load it without booting anything.
 */
final class Kind
{
    public const TEXT = 'text';
    public const RICH_TEXT = 'richText';
    public const INTEGER = 'integer';
    public const FLOAT = 'float';
    public const BOOLEAN = 'boolean';
    public const DATE = 'date';
    public const OPTION = 'option';
    public const OPTIONS = 'options';
    public const COLOR = 'color';
    public const RELATION = 'relation';
    public const BLOCKS = 'blocks';
    public const TABLE = 'table';
    public const LINK = 'link';
    public const MONEY = 'money';
    public const JSON = 'json';

    public const ALL = [
        self::TEXT,
        self::RICH_TEXT,
        self::INTEGER,
        self::FLOAT,
        self::BOOLEAN,
        self::DATE,
        self::OPTION,
        self::OPTIONS,
        self::COLOR,
        self::RELATION,
        self::BLOCKS,
        self::TABLE,
        self::LINK,
        self::MONEY,
        self::JSON,
    ];

    /**
     * Kinds whose column is never NULL. Lists are stored as `[]` when empty and a lightswitch
     * is off rather than missing, so a reader never has to tell "empty" from "absent".
     */
    public const NOT_NULL = [
        self::BOOLEAN,
        self::OPTIONS,
        self::RELATION,
        self::BLOCKS,
        self::TABLE,
    ];

    /** Kinds stored as a JSON document rather than a scalar column. */
    public const JSON_STORED = [
        self::OPTIONS,
        self::RELATION,
        self::BLOCKS,
        self::TABLE,
        self::LINK,
        self::MONEY,
        self::JSON,
    ];

    /** What a relation field points at, when it's one Dovetail publishes. */
    public const TARGET_ENTRIES = 'entries';
    public const TARGET_ASSETS = 'assets';
    public const TARGET_USERS = 'users';
    public const TARGET_CATEGORIES = 'categories';
    public const TARGET_TAGS = 'tags';
    public const TARGET_ELEMENTS = 'elements';

    public static function isValid(string $kind): bool
    {
        return in_array($kind, self::ALL, true);
    }

    public static function isNullable(string $kind): bool
    {
        return !in_array($kind, self::NOT_NULL, true);
    }

    public static function isJson(string $kind): bool
    {
        return in_array($kind, self::JSON_STORED, true);
    }
}
