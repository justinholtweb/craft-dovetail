<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Models;

use CraftCms\Cms\Plugin\PluginSettings;
use Illuminate\Validation\Rule;
use Override;

/**
 * Dovetail's settings. The keys are the same as Dovetail 5's, so an upgraded site keeps its
 * project config, and `config/craft/dovetail.php` overrides any of them.
 *
 * Text settings are nullable: Laravel turns a blank field into null before Craft assigns it.
 */
class Settings extends PluginSettings
{
    public const string PUBLISH_TABLES = 'tables';

    public const string PUBLISH_JSON = 'json';

    public const string PUBLISH_BOTH = 'both';

    /** Where content is published: read-only tables in Craft's database, JSON files, or both. */
    public ?string $publishTo = self::PUBLISH_TABLES;

    /** @var string|list<string>|null Section handles to publish, or `*` for all of them. */
    public string|array|null $sections = '*';

    /** Publish a shared table of assets, so asset relations can be resolved. */
    public bool $publishAssets = true;

    /** @var string|list<string>|null Volume handles whose assets are published, or `*`. */
    public string|array|null $volumes = '*';

    /** Where JSON files are written. Aliases and environment variables are resolved. */
    public ?string $jsonPath = '@storage/dovetail';

    /** Re-publish entries and assets as they're saved. Off, only `dovetail:sync` refills. */
    public bool $autoSync = true;

    /** Sync through the queue. Off, saves are synced before the response is sent. */
    public bool $useQueue = true;

    /** The language the Code screen opens on: `rust` (recommended) or `go`. */
    public ?string $defaultLanguage = 'rust';

    /** The package name of generated Go. */
    public ?string $goPackage = 'dovetail';

    #[Override]
    public function getRules(): array
    {
        return [
            'publishTo' => ['required', Rule::in([self::PUBLISH_TABLES, self::PUBLISH_JSON, self::PUBLISH_BOTH])],
            'defaultLanguage' => ['required', Rule::in(['rust', 'go'])],
            'goPackage' => ['required', 'regex:/^[a-z][a-z0-9]*$/'],
            'jsonPath' => ['required', 'string'],
            'publishAssets' => ['boolean'],
            'autoSync' => ['boolean'],
            'useQueue' => ['boolean'],
        ];
    }

    #[Override]
    public function getMessages(): array
    {
        return [
            'goPackage.regex' => 'A Go package name is lowercase letters and digits, starting with a letter.',
        ];
    }

    /** @return list<string>|null Section handles, or null for all of them. */
    public function sectionHandles(): ?array
    {
        return self::handleList($this->sections);
    }

    /** @return list<string>|null Volume handles, or null for all of them. */
    public function volumeHandles(): ?array
    {
        return self::handleList($this->volumes);
    }

    public function publishesTables(): bool
    {
        return in_array($this->publishTo, [self::PUBLISH_TABLES, self::PUBLISH_BOTH], true);
    }

    public function publishesJson(): bool
    {
        return in_array($this->publishTo, [self::PUBLISH_JSON, self::PUBLISH_BOTH], true);
    }

    /**
     * @param  string|array<array-key, mixed>|null  $value
     * @return list<string>|null
     */
    public static function handleList(string|array|null $value): ?array
    {
        if ($value === null || $value === '' || $value === '*' || $value === []) {
            return null;
        }

        if (is_string($value)) {
            $value = preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        $handles = [];
        foreach ($value as $handle) {
            if (is_string($handle) && $handle !== '' && $handle !== '*') {
                $handles[] = $handle;
            } elseif ($handle === '*') {
                return null;
            }
        }

        return $handles === [] ? null : array_values(array_unique($handles));
    }
}
