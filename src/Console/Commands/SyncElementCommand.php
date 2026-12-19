<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Dovetail\Services\Sync;

/**
 * Re-publishes one entry or asset now.
 */
class SyncElementCommand extends Command
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'dovetail:sync:element {id : The entry or asset ID}';

    #[\Override]
    protected $description = 'Re-publishes one entry or asset to Dovetail now.';

    #[\Override]
    protected $aliases = ['dovetail/sync/element'];

    public function handle(Sync $sync): int
    {
        $id = (int) $this->argument('id');
        $touched = $sync->syncNow([$id]);

        $this->line($touched === [] ? "Element {$id} isn’t published." : "Synced element {$id} into ".implode(', ', $touched).'.');

        return self::SUCCESS;
    }
}
