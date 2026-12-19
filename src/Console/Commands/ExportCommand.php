<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Dovetail\Services\Contracts;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes the published contract (or the draft, with --draft) as JSON.
 */
class ExportCommand extends Command
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'dovetail:contract:export
        {--draft : Export the live model rather than the published contract}
        {--file= : Where to write it; stdout when omitted}';

    #[\Override]
    protected $description = 'Writes the Dovetail contract as JSON.';

    #[\Override]
    protected $aliases = ['dovetail/contract/export'];

    public function handle(Contracts $contracts): int
    {
        $contract = $this->option('draft') ? $contracts->draft() : $contracts->published();

        if ($contract === null) {
            $this->error('Nothing published yet. Use --draft to export the live model.');

            return self::FAILURE;
        }

        $file = $this->option('file');
        if (! is_string($file) || $file === '') {
            $this->output->write($contract->toJson(), false, OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        file_put_contents($file, $contract->toJson());
        $this->info("Wrote {$file}");

        return self::SUCCESS;
    }
}
