<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Services;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\Env;
use DateTimeInterface;
use Illuminate\Support\Facades\File;
use JustinHoltWeb\Dovetail\Contract\Contract;
use JustinHoltWeb\Dovetail\Contract\TypeDef;
use JustinHoltWeb\Dovetail\Plugin;
use RuntimeException;

/**
 * Publishes the contract and its content as JSON files, for readers that don't want a database.
 *
 * Layout, under the configured directory:
 *
 *     contract.json                    the published contract
 *     <table>.json                     every published row of one type, all sites
 *
 * A type's file is rewritten whole, atomically (write to a temp file, then rename), so a reader
 * never sees half a file. That suits small and medium sites; on large ones publish to tables.
 */
class JsonWriter
{
    public function __construct(
        private readonly Projector $projector,
    ) {}

    public function directory(): string
    {
        $path = Env::parse(Plugin::settings()->jsonPath);
        if ($path === null || $path === '' || str_starts_with($path, '@')) {
            throw new RuntimeException('Dovetail’s JSON path doesn’t resolve to a directory.');
        }

        return rtrim($path, '/\\');
    }

    public function writeContract(Contract $contract): void
    {
        $this->put('contract.json', $contract->toJson());
    }

    /**
     * Rewrites one type's file from the content as it is now.
     */
    public function writeType(Contract $contract, TypeDef $type): int
    {
        $rows = [];

        if ($type->role === TypeDef::ROLE_ASSET) {
            $query = Asset::find()->site('*')->status(null);
            $volumes = Plugin::settings()->volumeHandles();
            if ($volumes !== null) {
                $query->volume($volumes);
            }
            $query->chunk(200, function (iterable $assets) use (&$rows): void {
                foreach ($assets as $asset) {
                    $rows[] = $this->encode($this->projector->assetRow($asset));
                }
            });
        } else {
            // Craft's own order for the section: tree order in a structure, newest first in a
            // channel.
            Entry::find()
                ->section($type->section)
                ->type($type->entryType)
                ->site('*')
                ->status(Projector::PUBLISHED_STATUSES)
                ->chunk(200, function (iterable $entries) use (&$rows, $contract, $type): void {
                    foreach ($entries as $entry) {
                        if ($this->projector->isPublishable($entry)) {
                            $rows[] = $this->encode($this->projector->entryRow($contract, $type, $entry));
                        }
                    }
                });
        }

        $this->put($type->table.'.json', json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n");

        return count($rows);
    }

    public function deleteType(TypeDef $type): void
    {
        $file = $this->directory().DIRECTORY_SEPARATOR.$type->table.'.json';
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * The files currently published, with their sizes.
     *
     * @return array<string, int>
     */
    public function files(): array
    {
        $dir = $this->directory();
        if (! is_dir($dir)) {
            return [];
        }

        $files = [];
        foreach (glob($dir.DIRECTORY_SEPARATOR.'*.json') ?: [] as $file) {
            $files[basename($file)] = (int) filesize($file);
        }
        ksort($files);

        return $files;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function encode(array $row): array
    {
        unset($row['id']);

        foreach ($row as $key => $value) {
            if ($value instanceof DateTimeInterface) {
                $row[$key] = $value->format(DateTimeInterface::ATOM);
            }
        }

        return $row;
    }

    private function put(string $name, string $contents): void
    {
        $dir = $this->directory();
        File::ensureDirectoryExists($dir);

        $tmp = $dir.DIRECTORY_SEPARATOR.'.'.$name.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (file_put_contents($tmp, $contents) === false) {
            throw new RuntimeException("Couldn’t write {$tmp}.");
        }

        if (! rename($tmp, $dir.DIRECTORY_SEPARATOR.$name)) {
            @unlink($tmp);
            throw new RuntimeException("Couldn’t move {$name} into place.");
        }
    }
}
