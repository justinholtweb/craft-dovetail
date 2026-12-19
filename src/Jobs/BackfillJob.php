<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Jobs;

use CraftCms\Cms\Queue\Job;
use JustinHoltWeb\Dovetail\Contract\TypeDef;
use JustinHoltWeb\Dovetail\Services\Contracts;
use JustinHoltWeb\Dovetail\Services\Sync;
use Override;

use function CraftCms\Cms\t;

/**
 * Fills freshly built tables (and JSON files) after a publish.
 */
class BackfillJob extends Job
{
    /**
     * @param  list<string>  $typeKeys
     */
    public function __construct(
        public array $typeKeys = [],
    ) {
        parent::__construct();
    }

    public function handle(Contracts $contracts, Sync $sync): void
    {
        $contract = $contracts->published(true);
        if ($contract === null) {
            return;
        }

        $types = array_values(array_filter(array_map(fn (string $key) => $contract->type($key), $this->typeKeys)));
        $count = count($types);

        foreach ($types as $i => $type) {
            /** @var TypeDef $type */
            $sync->backfill($contract, $type, function (int $done, int $total) use ($i, $count, $type): void {
                $fraction = ($i + ($total > 0 ? $done / $total : 1)) / max(1, $count);
                $this->setProgress(max(0, min(100, (int) round($fraction * 100))), t('{type}: {done} of {total}', [
                    'type' => $type->name,
                    'done' => $done,
                    'total' => $total,
                ], category: 'dovetail'));
            });
        }
    }

    #[Override]
    protected function defaultDescription(): string
    {
        return t('Filling Dovetail tables', category: 'dovetail');
    }
}
