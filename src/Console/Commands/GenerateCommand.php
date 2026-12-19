<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use JustinHoltWeb\Dovetail\Services\Contracts;
use JustinHoltWeb\Dovetail\Services\Generators;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Generates code from the published contract.
 *
 * ```sh
 * php artisan dovetail:generate rust --output=../site-rs/src/models/dovetail.rs
 * php artisan dovetail:generate go --output=../site-go/models/dovetail/dovetail.go
 * php artisan dovetail:generate rust --output=../site-rs/src/models --check   # for CI
 * ```
 */
class GenerateCommand extends Command
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'dovetail:generate
        {language=rust : rust (recommended) or go}
        {--output= : A file, or a directory to write the default file name into; stdout when omitted}
        {--draft : Generate from the live model instead of the published contract}
        {--check : Exit 1 if the file at --output differs from what would be generated}';

    #[\Override]
    protected $description = 'Generates Laravel Rust or Laravel Go models from the Dovetail contract.';

    #[\Override]
    protected $aliases = ['dovetail/generate'];

    public function handle(Generators $generators, Contracts $contracts): int
    {
        try {
            $generator = $generators->get((string) $this->argument('language'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }

        $contract = $this->option('draft') ? $contracts->draft() : $contracts->published();
        if ($contract === null) {
            $this->error('Nothing published yet. Run dovetail:contract:publish, or pass --draft.');

            return self::FAILURE;
        }

        $code = $generator->generate($contract);
        $output = $this->option('output');

        if (! is_string($output) || $output === '') {
            $this->output->write($code, false, OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        $path = is_dir($output) ? rtrim($output, '/').'/'.$generator->fileName() : $output;

        if ($this->option('check')) {
            if (! is_file($path) || file_get_contents($path) !== $code) {
                $this->error("{$path} is out of date with contract {$contract->shortHash()}.");

                return self::FAILURE;
            }
            $this->info("{$path} is current.");

            return self::SUCCESS;
        }

        File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, $code);
        $this->info("Wrote {$path} (contract {$contract->shortHash()}).");

        return self::SUCCESS;
    }
}
