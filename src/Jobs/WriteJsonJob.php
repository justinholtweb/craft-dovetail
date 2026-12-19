<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Jobs;

use CraftCms\Cms\Queue\Job;
use JustinHoltWeb\Dovetail\Services\Sync;
use Override;

use function CraftCms\Cms\t;

/**
 * Rewrites the JSON files of types that lost a row.
 */
class WriteJsonJob extends Job
{
    /**
     * @param  list<string>  $typeKeys
     */
    public function __construct(
        public array $typeKeys = [],
    ) {
        parent::__construct();
    }

    public function handle(Sync $sync): void
    {
        $sync->writeJson($this->typeKeys);
    }

    #[Override]
    protected function defaultDescription(): string
    {
        return t('Rewriting Dovetail JSON', category: 'dovetail');
    }
}
