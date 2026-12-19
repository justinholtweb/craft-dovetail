<?php

namespace justinholtweb\dovetail\queue;

use Craft;
use craft\queue\BaseJob;
use justinholtweb\dovetail\Plugin;

/**
 * Re-projects the entries and assets saved during one request.
 */
class SyncJob extends BaseJob
{
    /** @var list<int> */
    public array $elementIds = [];

    public function execute($queue): void
    {
        Plugin::getInstance()->sync->syncNow(array_map('intval', $this->elementIds));
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('dovetail', 'Publishing {count, plural, =1{one element} other{# elements}} to Dovetail', [
            'count' => count($this->elementIds),
        ]);
    }
}
