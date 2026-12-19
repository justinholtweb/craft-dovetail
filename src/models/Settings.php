<?php

namespace justinholtweb\dovetail\models;

use craft\base\Model;

/**
 * Dovetail's settings. Every one can be set in config/dovetail.php, which wins over the CP.
 */
class Settings extends Model
{
    public const PUBLISH_TABLES = 'tables';
    public const PUBLISH_JSON = 'json';
    public const PUBLISH_BOTH = 'both';

    /** Where content is published: read-only tables in Craft's database, JSON files, or both. */
    public string $publishTo = self::PUBLISH_TABLES;

    /** @var string|list<string> Section handles to publish, or `*` for all of them. */
    public string|array $sections = '*';

    /** Publish a shared table of assets, so asset relations can be resolved. */
    public bool $publishAssets = true;

    /** @var string|list<string> Volume handles whose assets are published, or `*`. */
    public string|array $volumes = '*';

    /** Where JSON files are written. Aliases and environment variables are resolved. */
    public string $jsonPath = '@storage/dovetail';

    /** Re-publish entries and assets as they're saved. Off, only `dovetail/sync` refills. */
    public bool $autoSync = true;

    /** Sync through Craft's queue. Off, saves are synced before the response is sent. */
    public bool $useQueue = true;

    /** The language the Code screen opens on: `rust` (recommended) or `go`. */
    public string $defaultLanguage = 'rust';

    /** The package name of generated Go. */
    public string $goPackage = 'dovetail';

    protected function defineRules(): array
    {
        return [
            [['publishTo'], 'in', 'range' => [self::PUBLISH_TABLES, self::PUBLISH_JSON, self::PUBLISH_BOTH]],
            [['defaultLanguage'], 'in', 'range' => ['rust', 'go']],
            [['goPackage'], 'match', 'pattern' => '/^[a-z][a-z0-9]*$/', 'message' => 'A Go package name is lowercase letters and digits, starting with a letter.'],
            [['jsonPath'], 'required'],
            [['publishAssets', 'autoSync', 'useQueue'], 'boolean'],
            [['sections', 'volumes'], 'validateHandleList'],
        ];
    }

    public function validateHandleList(string $attribute): void
    {
        $value = $this->$attribute;

        if ($value === '*' || $value === '' || $value === null) {
            $this->$attribute = '*';
            return;
        }

        if (is_string($value)) {
            $value = preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        $this->$attribute = array_values(array_unique(array_filter(array_map('strval', (array)$value))));
        if ($this->$attribute === []) {
            $this->$attribute = '*';
        }
    }
}
