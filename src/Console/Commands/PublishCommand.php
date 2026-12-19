<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Dovetail\Console\Commands\Concerns\PrintsChanges;
use JustinHoltWeb\Dovetail\Contract\Change;
use JustinHoltWeb\Dovetail\Contract\ContractDiffer;
use JustinHoltWeb\Dovetail\Services\Contracts;
use JustinHoltWeb\Dovetail\Services\Publisher;

/**
 * Publishes the live content model as the new contract.
 *
 * ```sh
 * php artisan dovetail:contract:publish --yes --note="deploy 412"   # in a deploy script
 * ```
 */
class PublishCommand extends Command
{
    use CraftCommand;
    use PrintsChanges;

    #[\Override]
    protected $signature = 'dovetail:contract:publish
        {--yes : Publish even when there are breaking changes, without asking}
        {--now : Fill tables now instead of in the queue}
        {--note= : A note recorded with the publish}';

    #[\Override]
    protected $description = 'Publishes the live content model as the new Dovetail contract.';

    #[\Override]
    protected $aliases = ['dovetail/contract/publish'];

    public function handle(Contracts $contracts, Publisher $publisher): int
    {
        $changes = $contracts->pendingChanges();
        $this->printChanges($changes);

        if (ContractDiffer::tally($changes)[Change::BREAKING] > 0 && ! $this->option('yes')) {
            if (! $this->input->isInteractive() || ! $this->confirm('There are breaking changes. Code generated from the old contract won’t match. Publish anyway?')) {
                $this->error('Not published. Pass --yes to publish breaking changes non-interactively.');

                return self::FAILURE;
            }
        }

        $note = $this->option('note');
        $result = $publisher->publish(is_string($note) && $note !== '' ? $note : null, ! $this->option('now'));
        $contract = $result['contract'];

        $this->info('Published '.$contract->shortHash().'.');
        foreach ($result['dropped'] as $table) {
            $this->line("  dropped {$table}");
        }
        foreach ($result['rebuilt'] as $key) {
            $this->line('  built '.$contract->tableName($contract->types[$key]));
        }
        foreach ($result['backfilled'] as $key => $count) {
            $this->line("  filled {$key}: {$count}");
        }
        if ($result['queued']) {
            $this->line('  filling in the queue');
        }

        return self::SUCCESS;
    }
}
