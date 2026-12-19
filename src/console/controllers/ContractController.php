<?php

namespace justinholtweb\dovetail\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use justinholtweb\dovetail\contract\Change;
use justinholtweb\dovetail\contract\ContractDiffer;
use justinholtweb\dovetail\Plugin;
use yii\console\ExitCode;

/**
 * Shows, diffs and publishes the content contract.
 *
 *     php craft dovetail/contract            status and pending changes
 *     php craft dovetail/contract/publish    publish the live model (add --yes in deploy scripts)
 *     php craft dovetail/contract/export     write the contract as JSON
 */
class ContractController extends Controller
{
    public $defaultAction = 'status';

    /** Publish even when there are breaking changes, without asking. */
    public bool $yes = false;

    /** Fill tables now instead of in the queue. */
    public bool $now = false;

    /** A note recorded with the publish. */
    public ?string $note = null;

    /** Export the draft (the live model) rather than the published contract. */
    public bool $draft = false;

    /** Where to write the export; stdout when omitted. */
    public ?string $file = null;

    /** Exit 1 from `status` when the live model differs from the published contract. For CI. */
    public bool $failOnChanges = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), match ($actionID) {
            'publish' => ['yes', 'now', 'note'],
            'export' => ['draft', 'file'],
            'status' => ['failOnChanges'],
            default => [],
        });
    }

    /**
     * Shows the published contract and what publishing the live model would change.
     */
    public function actionStatus(): int
    {
        $contracts = Plugin::getInstance()->contracts;
        $published = $contracts->published();

        if ($published === null) {
            $this->stdout("Nothing published yet.\n", Console::FG_YELLOW);
        } else {
            $this->stdout('Published: ' . $published->shortHash() . ' at ' . $published->publishedAt . "\n");
            $this->stdout(sprintf("  %d table(s), %d block type(s)\n", count($published->tableTypes()), count($published->blockTypes())));
        }

        $changes = $contracts->pendingChanges();
        $this->printChanges($changes);

        return $this->failOnChanges && $changes !== [] ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    /**
     * Publishes the live content model as the new contract.
     */
    public function actionPublish(): int
    {
        $plugin = Plugin::getInstance();
        $changes = $plugin->contracts->pendingChanges();
        $this->printChanges($changes);

        $tally = ContractDiffer::tally($changes);
        if ($tally[Change::BREAKING] > 0 && !$this->yes) {
            if (!$this->interactive || !$this->confirm('There are breaking changes. Code generated from the old contract won’t match. Publish anyway?')) {
                $this->stderr("Not published. Pass --yes to publish breaking changes non-interactively.\n", Console::FG_RED);
                return ExitCode::UNSPECIFIED_ERROR;
            }
        }

        $result = $plugin->publisher->publish($this->note, !$this->now);

        $this->stdout('Published ' . $result['contract']->shortHash() . ".\n", Console::FG_GREEN);
        foreach ($result['dropped'] as $table) {
            $this->stdout("  dropped {$table}\n");
        }
        foreach ($result['rebuilt'] as $key) {
            $this->stdout('  built ' . $result['contract']->tableName($result['contract']->types[$key]) . "\n");
        }
        foreach ($result['backfilled'] as $key => $count) {
            $this->stdout("  filled {$key}: {$count}\n");
        }
        if ($result['queued']) {
            $this->stdout("  filling in the queue\n");
        }

        return ExitCode::OK;
    }

    /**
     * Writes the published contract (or the draft, with --draft) as JSON.
     */
    public function actionExport(): int
    {
        $contracts = Plugin::getInstance()->contracts;
        $contract = $this->draft ? $contracts->draft() : $contracts->published();

        if ($contract === null) {
            $this->stderr("Nothing published yet. Use --draft to export the live model.\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }

        if ($this->file === null) {
            $this->stdout($contract->toJson());
            return ExitCode::OK;
        }

        file_put_contents($this->file, $contract->toJson());
        $this->stdout("Wrote {$this->file}\n", Console::FG_GREEN);

        return ExitCode::OK;
    }

    /**
     * @param list<Change> $changes
     */
    private function printChanges(array $changes): void
    {
        if ($changes === []) {
            $this->stdout("No changes: the live model matches the published contract.\n", Console::FG_GREEN);
            return;
        }

        $tally = ContractDiffer::tally($changes);
        $this->stdout(sprintf("\n%d breaking, %d additive, %d cosmetic:\n", $tally['breaking'], $tally['additive'], $tally['cosmetic']));

        foreach ($changes as $change) {
            [$mark, $color] = match ($change->severity) {
                Change::BREAKING => ['!', Console::FG_RED],
                Change::ADDITIVE => ['+', Console::FG_GREEN],
                default => ['~', Console::FG_GREY],
            };
            $this->stdout("  {$mark} ", $color);
            $this->stdout(str_pad($change->type, 24) . ' ' . $change->message . ($change->rebuildsTable ? ' [rebuilds table]' : '') . "\n");
        }
        $this->stdout("\n");
    }
}
