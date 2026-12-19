<?php

namespace justinholtweb\dovetail\services;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\Entry;
use justinholtweb\dovetail\contract\Contract;
use justinholtweb\dovetail\contract\TypeDef;
use justinholtweb\dovetail\Plugin;
use justinholtweb\dovetail\queue\SyncJob;
use justinholtweb\dovetail\queue\WriteJsonJob;
use Throwable;
use yii\base\Application as BaseApplication;
use yii\base\Component;
use yii\base\Event;
use yii\queue\Queue;

/**
 * Keeps published rows in step with Craft as entries and assets are saved, moved and deleted.
 *
 * Saves are collected for the length of the request and handed to one queue job at the end, so a
 * save that propagates to five sites, or a Matrix save that touches twenty nested entries, is
 * synced once.
 */
class Sync extends Component
{
    /** @var array<int, true> */
    private array $pending = [];

    /** @var array<string, true> JSON type files to rewrite. */
    private array $pendingJson = [];

    private bool $flushRegistered = false;

    public function tablesEnabled(): bool
    {
        return in_array(Plugin::getInstance()->getSettings()->publishTo, ['tables', 'both'], true);
    }

    public function jsonEnabled(): bool
    {
        return in_array(Plugin::getInstance()->getSettings()->publishTo, ['json', 'both'], true);
    }

    /** @return list<string>|null Volume handles, or null for all. */
    public function configuredVolumes(): ?array
    {
        $volumes = Plugin::getInstance()->getSettings()->volumes;

        return $volumes === '*' || $volumes === [] ? null : array_values((array)$volumes);
    }

    /**
     * Notes that an element changed. It's synced at the end of the request (or straight away when
     * the queue is off).
     */
    public function touch(ElementInterface $element): void
    {
        $contract = Plugin::getInstance()->contracts->published();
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
            if (!$this->assetIsPublished($contract, $element)) {
                return;
            }
        } else {
            return;
        }

        $this->pending[(int)$element->id] = true;
        $this->registerFlush();
    }

    /**
     * Removes a deleted element's rows straight away; a deleted nested entry resyncs its owner.
     */
    public function forget(ElementInterface $element): void
    {
        $contract = Plugin::getInstance()->contracts->published();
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
            Plugin::getInstance()->tables->delete($contract, $type, (int)$element->id);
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
     * @param list<int> $elementIds
     * @return list<string> Keys of the types touched.
     */
    public function syncNow(array $elementIds): array
    {
        $plugin = Plugin::getInstance();
        $contract = $plugin->contracts->published();
        if ($contract === null || $elementIds === []) {
            return [];
        }

        $touched = [];

        foreach ($elementIds as $elementId) {
            $elementType = Craft::$app->getElements()->getElementTypeById($elementId);

            try {
                if ($elementType === Entry::class) {
                    $key = $this->syncEntry($contract, $elementId);
                } elseif ($elementType === Asset::class) {
                    $key = $this->syncAsset($contract, $elementId);
                } else {
                    $key = null;
                }
            } catch (Throwable $e) {
                Craft::error("Dovetail couldn’t sync element {$elementId}: {$e->getMessage()}", Plugin::LOG_CATEGORY);
                Craft::$app->getErrorHandler()->logException($e);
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
                    $plugin->json->writeType($contract, $type);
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
            $type ??= $this->typeForEntry($contract, $entry);
            if ($type === null) {
                break;
            }

            if (!Plugin::getInstance()->projector->isPublishable($entry)) {
                continue;
            }

            if ($this->tablesEnabled()) {
                Plugin::getInstance()->tables->upsert($contract, $type, Plugin::getInstance()->projector->entryRow($contract, $type, $entry));
            }
            $kept[] = (int)$entry->siteId;
        }

        if ($type === null) {
            // Moved out of a published section or type, or gone. Clear it from every table.
            if ($this->tablesEnabled()) {
                foreach ($contract->entryTypes() as $candidate) {
                    Plugin::getInstance()->tables->delete($contract, $candidate, $elementId);
                }
            }

            return null;
        }

        if ($this->tablesEnabled()) {
            Plugin::getInstance()->tables->deleteOtherSites($contract, $type, $elementId, $kept);
            // An entry whose type changed still has a row in its old type's table.
            foreach ($contract->entryTypes() as $other) {
                if ($other->key !== $type->key) {
                    Plugin::getInstance()->tables->delete($contract, $other, $elementId);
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

        $variants = Asset::find()->id($elementId)->site('*')->status(null)->all();
        $kept = [];

        foreach ($variants as $asset) {
            if (!$this->assetIsPublished($contract, $asset)) {
                continue;
            }
            if ($this->tablesEnabled()) {
                Plugin::getInstance()->tables->upsert($contract, $type, Plugin::getInstance()->projector->assetRow($asset));
            }
            $kept[] = (int)$asset->siteId;
        }

        if ($this->tablesEnabled()) {
            Plugin::getInstance()->tables->deleteOtherSites($contract, $type, $elementId, $kept);
        }

        return $type->key;
    }

    /**
     * Refills one type from scratch.
     *
     * @param callable(int $done, int $total): void|null $progress
     */
    public function backfill(Contract $contract, TypeDef $type, ?callable $progress = null): int
    {
        $plugin = Plugin::getInstance();

        if ($this->jsonEnabled()) {
            $count = $plugin->json->writeType($contract, $type);
            if (!$this->tablesEnabled()) {
                return $count;
            }
        }

        $tables = $plugin->tables;
        if (!$tables->exists($contract, $type)) {
            $tables->rebuild($contract, $type);
        } else {
            $tables->truncate($contract, $type);
        }

        if ($type->role === TypeDef::ROLE_ASSET) {
            $query = Asset::find()->site('*')->status(null);
            $volumes = $this->configuredVolumes();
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

        $total = (int)$query->count();
        $done = 0;

        foreach ($query->each(100) as $element) {
            if ($element instanceof Entry) {
                if ($plugin->projector->isPublishable($element)) {
                    $tables->upsert($contract, $type, $plugin->projector->entryRow($contract, $type, $element));
                }
            } elseif ($element instanceof Asset) {
                $tables->upsert($contract, $type, $plugin->projector->assetRow($element));
            }

            $done++;
            if ($progress !== null && ($done % 25 === 0 || $done === $total)) {
                $progress($done, $total);
            }
        }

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

        return $contract->typeFor($section->handle, $entryType->handle);
    }

    private function assetIsPublished(Contract $contract, Asset $asset): bool
    {
        if ($contract->assetType() === null) {
            return false;
        }

        $volumes = $this->configuredVolumes();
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
        while ($entry->fieldId !== null && !isset($seen[$entry->id])) {
            $seen[$entry->id] = true;
            try {
                $owner = $entry->getPrimaryOwner();
            } catch (Throwable) {
                break;
            }
            if (!$owner instanceof Entry) {
                break;
            }
            $entry = $owner;
        }

        return $entry;
    }

    private function registerFlush(): void
    {
        if ($this->flushRegistered) {
            return;
        }

        $this->flushRegistered = true;

        // The end of the request, for CP saves and console commands; and the end of each queue
        // job, because a long-running worker (`queue/listen`) never reaches the end of its
        // request. Whichever comes first flushes; the other then finds nothing to do.
        Craft::$app->on(BaseApplication::EVENT_AFTER_REQUEST, [$this, 'flush']);
        Event::on(Queue::class, Queue::EVENT_AFTER_EXEC, [$this, 'flush']);
        Event::on(Queue::class, Queue::EVENT_AFTER_ERROR, [$this, 'flush']);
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
        $this->flushRegistered = false;
        Craft::$app->off(BaseApplication::EVENT_AFTER_REQUEST, [$this, 'flush']);
        Event::off(Queue::class, Queue::EVENT_AFTER_EXEC, [$this, 'flush']);
        Event::off(Queue::class, Queue::EVENT_AFTER_ERROR, [$this, 'flush']);

        if ($ids === [] && $json === []) {
            return;
        }

        if (!Plugin::getInstance()->getSettings()->useQueue) {
            $this->syncNow($ids);
            $this->writeJson($json);
            return;
        }

        if ($ids !== []) {
            Craft::$app->getQueue()->push(new SyncJob(['elementIds' => $ids]));
        }

        if ($json !== []) {
            Craft::$app->getQueue()->push(new WriteJsonJob(['typeKeys' => $json]));
        }
    }

    /**
     * @param list<string> $typeKeys
     */
    public function writeJson(array $typeKeys): void
    {
        $contract = Plugin::getInstance()->contracts->published();
        if ($contract === null || !$this->jsonEnabled()) {
            return;
        }

        foreach ($typeKeys as $key) {
            $type = $contract->type($key);
            if ($type !== null && $type->hasTable()) {
                Plugin::getInstance()->json->writeType($contract, $type);
            }
        }
    }
}
