<?php

namespace justinholtweb\dovetail\services;

use Craft;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\helpers\FileHelper;
use DateTimeInterface;
use justinholtweb\dovetail\contract\Contract;
use justinholtweb\dovetail\contract\TypeDef;
use justinholtweb\dovetail\Plugin;
use RuntimeException;
use yii\base\Component;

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
class JsonWriter extends Component
{
    public function directory(): string
    {
        $path = Craft::getAlias(Plugin::getInstance()->getSettings()->jsonPath);
        if ($path === '') {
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
        $projector = Plugin::getInstance()->projector;
        $rows = [];

        if ($type->role === TypeDef::ROLE_ASSET) {
            $query = Asset::find()->site('*')->status(null);
            $volumes = Plugin::getInstance()->sync->configuredVolumes();
            if ($volumes !== null) {
                $query->volume($volumes);
            }
            foreach ($query->each(200) as $asset) {
                /** @var Asset $asset */
                $rows[] = $this->encode($projector->assetRow($asset));
            }
        } else {
            $query = Entry::find()
                ->section($type->section)
                ->type($type->entryType)
                ->site('*')
                // Craft's own order for the section: tree order in a structure, newest first
                // in a channel.
                ->status(Projector::PUBLISHED_STATUSES);

            foreach ($query->each(200) as $entry) {
                /** @var Entry $entry */
                if ($projector->isPublishable($entry)) {
                    $rows[] = $this->encode($projector->entryRow($contract, $type, $entry));
                }
            }
        }

        $this->put($type->table . '.json', json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) . "\n");

        return count($rows);
    }

    public function deleteType(TypeDef $type): void
    {
        $file = $this->directory() . DIRECTORY_SEPARATOR . $type->table . '.json';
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
        if (!is_dir($dir)) {
            return [];
        }

        $files = [];
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
            $files[basename($file)] = (int)filesize($file);
        }
        ksort($files);

        return $files;
    }

    /**
     * @param array<string, mixed> $row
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
        FileHelper::createDirectory($dir);

        $tmp = $dir . DIRECTORY_SEPARATOR . '.' . $name . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, $contents) === false) {
            throw new RuntimeException("Couldn’t write {$tmp}.");
        }

        if (!rename($tmp, $dir . DIRECTORY_SEPARATOR . $name)) {
            @unlink($tmp);
            throw new RuntimeException("Couldn’t move {$name} into place.");
        }
    }
}
