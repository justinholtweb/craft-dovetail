<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Jobs;

use CraftCms\Cms\Queue\Job;
use JustinHoltWeb\Dovetail\Services\Sync;
use Override;

use function CraftCms\Cms\t;

/**
 * Re-projects the entries and assets saved during one request or job.
 */
class SyncJob extends Job
{
    /**
     * @param  list<int>  $elementIds
     */
    public function __construct(
        public array $elementIds = [],
    ) {
        parent::__construct();
    }

    public function handle(Sync $sync): void
    {
        $sync->syncNow(array_map('intval', $this->elementIds));
    }

    #[Override]
    protected function defaultDescription(): string
    {
        return t('Publishing {count, plural, =1{one element} other{# elements}} to Dovetail', [
            'count' => count($this->elementIds),
        ], category: 'dovetail');
    }
}
