<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Dovetail\Console\Commands\Concerns\PrintsChanges;
use JustinHoltWeb\Dovetail\Services\Contracts;

/**
 * Shows the published contract and what publishing the live model would change.
 *
 * ```sh
 * php artisan dovetail:contract
 * php artisan dovetail:contract --fail-on-changes   # for CI
 * ```
 */
class ContractCommand extends Command
{
    use CraftCommand;
    use PrintsChanges;

    #[\Override]
    protected $signature = 'dovetail:contract
        {--fail-on-changes : Exit 1 when the live model differs from the published contract}';

    #[\Override]
    protected $description = 'Shows the published contract and what publishing the live model would change.';

    /** Dovetail 5's console command. */
    #[\Override]
    protected $aliases = ['dovetail/contract', 'dovetail/contract/status'];

    public function handle(Contracts $contracts): int
    {
        $published = $contracts->published();

        if ($published === null) {
            $this->warn('Nothing published yet.');
        } else {
            $this->line('Published: '.$published->shortHash().' at '.$published->publishedAt);
            $this->line(sprintf('  %d table(s), %d block type(s)', count($published->tableTypes()), count($published->blockTypes())));
        }

        $changes = $contracts->pendingChanges();
        $this->printChanges($changes);

        return $this->option('fail-on-changes') && $changes !== [] ? self::FAILURE : self::SUCCESS;
    }
}
