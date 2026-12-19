<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Console\Commands\Concerns;

use JustinHoltWeb\Dovetail\Contract\Change;
use JustinHoltWeb\Dovetail\Contract\ContractDiffer;

/**
 * Prints a graded list of contract changes, the same way on every command.
 */
trait PrintsChanges
{
    /**
     * @param  list<Change>  $changes
     */
    protected function printChanges(array $changes): void
    {
        if ($changes === []) {
            $this->info('No changes: the live model matches the published contract.');

            return;
        }

        $tally = ContractDiffer::tally($changes);
        $this->newLine();
        $this->line(sprintf('%d breaking, %d additive, %d cosmetic:', $tally['breaking'], $tally['additive'], $tally['cosmetic']));

        foreach ($changes as $change) {
            [$mark, $style] = match ($change->severity) {
                Change::BREAKING => ['!', 'fg=red'],
                Change::ADDITIVE => ['+', 'fg=green'],
                default => ['~', 'fg=gray'],
            };
            $this->line(sprintf(
                '  <%s>%s</> %s %s%s',
                $style,
                $mark,
                str_pad($change->type, 24),
                $change->message,
                $change->rebuildsTable ? ' [rebuilds table]' : '',
            ));
        }
        $this->newLine();
    }
}
