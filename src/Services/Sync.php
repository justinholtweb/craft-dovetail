<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Services;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\Facades\Elements;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Dovetail\Contract\Contract;
use JustinHoltWeb\Dovetail\Contract\TypeDef;
use JustinHoltWeb\Dovetail\Jobs\SyncJob;
use JustinHoltWeb\Dovetail\Jobs\WriteJsonJob;
use JustinHoltWeb\Dovetail\Plugin;
use Throwable;

/**
 * Keeps published rows in step with Craft as entries and assets are saved, moved and deleted.
 *
 * Saves are collected and handed to one queue job when the request ends, or when the queue job
 * that made them finishes (a long-running worker never reaches the end of a request). So a save
 * that propagates to five sites, or a Matrix save that touches twenty nested entries, is synced
 * once, and always after Craft's save transaction has committed.
 *
 * Bound as a singleton: the pending set has to outlive the scoped services of one job.
 */
class Sync
{
    /** @var array<int, true> */
    private array $pending = [];

    /** @var array<string, true> JSON type files to rewrite. */
    private array $pendingJson = [];

    private bool $terminatingRegistered = false;

    public function __construct(
        private readonly Projector $projector,
        private readonly TableWriter $tables,
        private readonly JsonWriter $json,
    ) {}

    private function contracts(): Contracts
    {
        return app(Contracts::class);
    }

    public function tablesEnabled(): bool
    {
        return Plugin::settings()->publishesTables();
    }

    public function jsonEnabled(): bool
    {
        return Plugin::settings()->publishesJson();
    }

    /**
     * Notes that an element changed. It's synced when the request or job ends.
     */
    public function touch(ElementInterface $element): void
    {
        $contract = $this->contracts()->published();
        if ($contract === null || $element->id === null) {
            return;
        }

        if ($element instanceof Entry) {
            if ($element->getIsDraft() || $element->getIsRevision()) {
                return;
            }
            $element = $this->rootOwner($element);
            if ($this->typeForEntry($contract, $element) === null) {
                return;
            }
        } elseif ($element instanceof Asset) {
            if (! $this->assetIsPublished($contract, $element)) {
                return;
            }
        } else {
            return;
        }

        $this->pending[(int) $element->id] = true;
        $this->registerFlush();
    }

    /**
     * Removes a deleted element's rows straight away; a deleted nested entry resyncs its owner.
     */
    public function forget(ElementInterface $element): void
    {
        $contract = $this->contracts()->published();
        if ($contract === null || $element->id === null) {
            return;
        }

        if ($element instanceof Entry) {
            if ($element->getIsDraft() || $element->getIsRevision()) {
                return;
            }

            $root = $this->rootOwner($element);
            if ($root !== $element) {
                $this->touch($root);

                return;
            }

            $type = $this->typeForEntry($contract, $element);
        } elseif ($element instanceof Asset) {
            $type = $contract->assetType();
        } else {
            return;
        }

        if ($type === null) {
            return;
        }

        if ($this->tablesEnabled()) {
            $this->tables->delete($contract, $type, (int) $element->id);
        }

        if ($this->jsonEnabled()) {
            $this->pendingJson[$type->key] = true;
            $this->registerFlush();
        }
    }

    /**
     * Re-projects elements in every site they're published in, and drops their rows from the
     * sites they're not.
     *
     * @param  list<int>  $elementIds
     * @return list<string> Keys of the types touched.
     */
    public function syncNow(array $elementIds): array
    {
        $contract = $this->contracts()->published();
        if ($contract === null || $elementIds === []) {
            return [];
        }

        $touched = [];

        foreach ($elementIds as $elementId) {
            $elementType = Elements::getElementTypeById($elementId);

            try {
                $key = match ($elementType) {
                    Entry::class => $this->syncEntry($contract, $elementId),
                    Asset::class => $this->syncAsset($contract, $elementId),
                    // Gone: clear it from every table.
                    null => $this->clearEverywhere($contract, $elementId),
                    default => null,
                };
            } catch (Throwable $e) {
                Log::error("Dovetail couldn’t sync element {$elementId}: {$e->getMessage()}", ['exception' => $e]);

                continue;
            }

            if ($key !== null) {
                $touched[$key] = true;
            }
        }

        if ($this->jsonEnabled()) {
            foreach (array_keys($touched) as $key) {
                $type = $contract->type($key);
                if ($type !== null) {
                    $this->json->writeType($contract, $type);
                }
            }
        }

        return array_keys($touched);
    }

    private function syncEntry(Contract $contract, int $elementId): ?string
    {
        $variants = Entry::find()
            ->id($elementId)
            ->site('*')
            ->status(null)
            ->drafts(false)
            ->revisions(false)
            ->all();

        $type = null;
        $kept = [];

        foreach ($variants as $entry) {
            if (! $entry instanceof Entry) {
                continue;
            }

            $type ??= $this->typeForEntry($contract, $entry);
            if ($type === null) {
                break;
            }

            if (! $this->projector->isPublishable($entry)) {
                continue;
            }

            if ($this->tablesEnabled()) {
                $this->tables->upsert($contract, $type, $this->projector->entryRow($contract, $type, $entry));
            }
            $kept[] = (int) $entry->siteId;
        }

        if ($type === null) {
            // Moved out of a published section or type, or gone. Clear it from every table.
            $this->clearEverywhere($contract, $elementId);

            return null;
        }

        if ($this->tablesEnabled()) {
            $this->tables->deleteOtherSites($contract, $type, $elementId, $kept);
            // An entry whose type changed still has a row in its old type's table.
            foreach ($contract->entryTypes() as $other) {
                if ($other->key !== $type->key) {
                    $this->tables->delete($contract, $other, $elementId);
                }
            }
        }

        return $type->key;
    }

    private function syncAsset(Contract $contract, int $elementId): ?string
    {
        $type = $contract->assetType();
        if ($type === null) {
            return null;
        }

        $kept = [];

        foreach (Asset::find()->id($elementId)->site('*')->status(null)->all() as $asset) {
            if (! $asset instanceof Asset || ! $this->assetIsPublished($contract, $asset)) {
                continue;
            }
            if ($this->tablesEnabled()) {
                $this->tables->upsert($contract, $type, $this->projector->assetRow($asset));
            }
            $kept[] = (int) $asset->siteId;
        }

        if ($this->tablesEnabled()) {
            $this->tables->deleteOtherSites($contract, $type, $elementId, $kept);
        }

        return $type->key;
    }

    private function clearEverywhere(Contract $contract, int $elementId): null
    {
        if ($this->tablesEnabled()) {
            foreach ($contract->tableTypes() as $candidate) {
                $this->tables->delete($contract, $candidate, $elementId);
            }
        }

        return null;
    }

    /**
     * Refills one type from scratch.
     *
     * @param  (callable(int, int): void)|null  $progress  Called with (done, total).
     */
    public function backfill(Contract $contract, TypeDef $type, ?callable $progress = null): int
    {
        if ($this->jsonEnabled()) {
            $count = $this->json->writeType($contract, $type);
            if (! $this->tablesEnabled()) {
                return $count;
            }
        }

        if (! $this->tables->exists($contract, $type)) {
            $this->tables->rebuild($contract, $type);
        } else {
            $this->tables->truncate($contract, $type);
        }

        if ($type->role === TypeDef::ROLE_ASSET) {
            $query = Asset::find()->site('*')->status(null);
            $volumes = Plugin::settings()->volumeHandles();
            if ($volumes !== null) {
                $query->volume($volumes);
            }
        } else {
            $query = Entry::find()
                ->section($type->section)
                ->type($type->entryType)
                ->site('*')
                ->status(Projector::PUBLISHED_STATUSES);
        }

        $total = (clone $query)->count();
        $done = 0;

        $query->chunk(100, function (iterable $elements) use ($contract, $type, $progress, $total, &$done): void {
            foreach ($elements as $element) {
                if ($element instanceof Entry) {
                    if ($this->projector->isPublishable($element)) {
                        $this->tables->upsert($contract, $type, $this->projector->entryRow($contract, $type, $element));
                    }
                } elseif ($element instanceof Asset) {
                    $this->tables->upsert($contract, $type, $this->projector->assetRow($element));
                }

                $done++;
                if ($progress !== null && ($done % 25 === 0 || $done === $total)) {
                    $progress($done, $total);
                }
            }
        });

        return $done;
    }

    public function typeForEntry(Contract $contract, Entry $entry): ?TypeDef
    {
        try {
            $section = $entry->getSection();
            $entryType = $entry->getType();
        } catch (Throwable) {
            return null;
        }

        if ($section === null) {
            return null;
        }

        return $contract->typeFor((string) $section->handle, (string) $entryType->handle);
    }

    private function assetIsPublished(Contract $contract, Asset $asset): bool
    {
        if ($contract->assetType() === null) {
            return false;
        }

        $volumes = Plugin::settings()->volumeHandles();
        if ($volumes === null) {
            return true;
        }

        try {
            return in_array($asset->getVolume()->handle, $volumes, true);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The top-level entry a nested entry belongs to: its own row is inside that entry's JSON.
     */
    public function rootOwner(Entry $entry): Entry
    {
        $seen = [];
        while ($entry->fieldId !== null && ! isset($seen[$entry->id])) {
            $seen[$entry->id] = true;
            try {
                $owner = $entry->getPrimaryOwner();
            } catch (Throwable) {
                break;
            }
            if (! $owner instanceof Entry) {
                break;
            }
            $entry = $owner;
        }

        return $entry;
    }

    /**
     * The end of the request, for CP saves and Artisan commands. Queue workers flush after each
     * job instead (see the plugin's JobProcessed / JobFailed listeners).
     */
    private function registerFlush(): void
    {
        if ($this->terminatingRegistered) {
            return;
        }

        $this->terminatingRegistered = true;
        app()->terminating(function (): void {
            $this->flush();
        });
    }

    /**
     * Hands everything collected so far to the queue (or syncs it now, when the queue is off).
     */
    public function flush(): void
    {
        $ids = array_keys($this->pending);
        $json = array_keys($this->pendingJson);
        $this->pending = [];
        $this->pendingJson = [];

        if ($ids === [] && $json === []) {
            return;
        }

        if (! Plugin::settings()->useQueue) {
            $this->syncNow($ids);
            $this->writeJson($json);

            return;
        }

        if ($ids !== []) {
            SyncJob::dispatch($ids);
        }

        if ($json !== []) {
            WriteJsonJob::dispatch($json);
        }
    }

    /**
     * @param  list<string>  $typeKeys
     */
    public function writeJson(array $typeKeys): void
    {
        $contract = $this->contracts()->published();
        if ($contract === null || ! $this->jsonEnabled()) {
            return;
        }

        foreach ($typeKeys as $key) {
            $type = $contract->type($key);
            if ($type !== null && $type->hasTable()) {
                $this->json->writeType($contract, $type);
            }
        }
    }

    /** Whether anything is waiting to be flushed. */
    public function hasPending(): bool
    {
        return $this->pending !== [] || $this->pendingJson !== [];
    }
}
