<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Dovetail\Services\Contracts;
use JustinHoltWeb\Dovetail\Services\Publisher;

/**
 * Refills published tables and JSON files.
 *
 * ```sh
 * php artisan dovetail:sync
 * php artisan dovetail:sync --type=blog.article,assets
 * ```
 */
class SyncCommand extends Command
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'dovetail:sync
        {--type= : Comma-separated type keys, such as blog.article,assets}';

    #[\Override]
    protected $description = 'Refills Dovetail’s published tables and JSON files.';

    #[\Override]
    protected $aliases = ['dovetail/sync', 'dovetail/sync/all'];

    public function handle(Contracts $contracts, Publisher $publisher): int
    {
        if ($contracts->published() === null) {
            $this->error('Nothing published yet.');

            return self::FAILURE;
        }

        $type = $this->option('type');
        $keys = is_string($type) && $type !== '' ? array_map('trim', explode(',', $type)) : null;

        $counts = $publisher->resync($keys, function (string $key, int $done, int $total): void {
            $this->output->write("\r  {$key}: {$done}/{$total}   ");
        });
        $this->newLine();

        foreach ($counts as $key => $count) {
            $this->info("{$key}: {$count} element(s)");
        }

        return self::SUCCESS;
    }
}
