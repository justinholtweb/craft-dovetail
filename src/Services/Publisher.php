<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Services;

use CraftCms\Cms\Cms;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Dovetail\Contract\Change;
use JustinHoltWeb\Dovetail\Contract\Contract;
use JustinHoltWeb\Dovetail\Contract\ContractDiffer;
use JustinHoltWeb\Dovetail\Jobs\BackfillJob;
use JustinHoltWeb\Dovetail\Plugin;

/**
 * Publishes a contract: records it, reshapes the tables it needs, and refills them.
 */
class Publisher
{
    public function __construct(
        private readonly Contracts $contracts,
        private readonly Sync $sync,
        private readonly TableWriter $tables,
        private readonly JsonWriter $json,
    ) {}

    /**
     * @param  bool  $queue  Refill tables in a queue job rather than now.
     * @return array{contract: Contract, changes: list<Change>, rebuilt: list<string>, dropped: list<string>, backfilled: array<string, int>, queued: bool}
     */
    public function publish(?string $note = null, bool $queue = true, ?Contract $draft = null): array
    {
        $draft ??= $this->contracts->draft(true);
        $old = $this->contracts->published(true) ?? Contract::empty($draft->tablePrefix);

        $contract = $draft->withPublishedAt(Contracts::now());
        $changes = ContractDiffer::compare($old, $contract);
        $rebuild = ContractDiffer::tablesToRebuild($old, $contract);
        $dropped = [];

        if ($this->sync->tablesEnabled()) {
            foreach (ContractDiffer::tablesToDrop($old, $contract) as $table) {
                $this->tables->drop($table);
                $dropped[] = $table;
            }

            // A table can go missing without the contract changing: publishing to tables was
            // switched on, or someone dropped it by hand.
            foreach ($contract->tableTypes() as $key => $type) {
                if (! in_array($key, $rebuild, true) && ! $this->tables->exists($contract, $type)) {
                    $rebuild[] = $key;
                }
            }

            foreach ($rebuild as $key) {
                $this->tables->rebuild($contract, $contract->types[$key]);
            }
        }

        if ($this->sync->jsonEnabled()) {
            foreach ($old->tableTypes() as $key => $type) {
                if ($contract->type($key) === null) {
                    $this->json->deleteType($type);
                }
            }
            $this->json->writeContract($contract);
        }

        $this->contracts->record($contract, $note);
        $this->tables->writeMeta([
            'contract_hash' => $contract->hash(),
            'published_at' => (string) $contract->publishedAt,
            'craft_version' => Cms::VERSION,
            'dovetail_version' => Plugin::getInstance()->version,
            'format' => (string) Contract::FORMAT,
        ]);

        // JSON files are always rewritten whole, so every type is refilled there; tables only
        // when they were just rebuilt.
        $toFill = $this->sync->jsonEnabled() ? array_keys($contract->tableTypes()) : $rebuild;

        $backfilled = [];
        if ($toFill !== []) {
            if ($queue && Plugin::settings()->useQueue) {
                BackfillJob::dispatch($toFill);
            } else {
                foreach ($toFill as $key) {
                    $backfilled[$key] = $this->sync->backfill($contract, $contract->types[$key]);
                }
            }
        }

        Log::info(sprintf(
            'Dovetail published contract %s: %d change(s), %d table(s) rebuilt, %d dropped.',
            $contract->shortHash(),
            count($changes),
            count($rebuild),
            count($dropped),
        ));

        return [
            'contract' => $contract,
            'changes' => $changes,
            'rebuilt' => $rebuild,
            'dropped' => $dropped,
            'backfilled' => $backfilled,
            'queued' => $toFill !== [] && $backfilled === [],
        ];
    }

    /**
     * Refills the published tables (and JSON) from scratch, without republishing.
     *
     * @param  list<string>|null  $typeKeys
     * @param  (callable(string, int, int): void)|null  $progress  Called with (type key, done, total).
     * @return array<string, int>
     */
    public function resync(?array $typeKeys = null, ?callable $progress = null): array
    {
        $contract = $this->contracts->published();
        if ($contract === null) {
            return [];
        }

        $counts = [];
        foreach ($contract->tableTypes() as $key => $type) {
            if ($typeKeys !== null && ! in_array($key, $typeKeys, true)) {
                continue;
            }
            $counts[$key] = $this->sync->backfill(
                $contract,
                $type,
                $progress === null ? null : fn (int $done, int $total) => $progress($key, $done, $total),
            );
        }

        return $counts;
    }
}
