<?php

namespace justinholtweb\dovetail\services;

use Craft;
use justinholtweb\dovetail\contract\Change;
use justinholtweb\dovetail\contract\Contract;
use justinholtweb\dovetail\contract\ContractDiffer;
use justinholtweb\dovetail\Plugin;
use justinholtweb\dovetail\queue\BackfillJob;
use yii\base\Component;

/**
 * Publishes a contract: records it, reshapes the tables it needs, and refills them.
 */
class Publisher extends Component
{
    /**
     * @param bool $queue Refill tables in a queue job rather than now.
     * @return array{contract: Contract, changes: list<Change>, rebuilt: list<string>, dropped: list<string>, backfilled: array<string, int>, queued: bool}
     */
    public function publish(?string $note = null, bool $queue = true, ?Contract $draft = null): array
    {
        $plugin = Plugin::getInstance();
        $sync = $plugin->sync;
        $draft ??= $plugin->contracts->draft(true);
        $old = $plugin->contracts->published() ?? Contract::empty($draft->tablePrefix);

        $contract = $draft->withPublishedAt(Contracts::now());
        $changes = ContractDiffer::compare($old, $contract);
        $rebuild = ContractDiffer::tablesToRebuild($old, $contract);
        $dropped = [];

        if ($sync->tablesEnabled()) {
            foreach (ContractDiffer::tablesToDrop($old, $contract) as $table) {
                $plugin->tables->drop($table);
                $dropped[] = $table;
            }

            // A table can go missing without the contract changing: publishing to tables was
            // switched on, or someone dropped it by hand.
            foreach ($contract->tableTypes() as $key => $type) {
                if (!in_array($key, $rebuild, true) && !$plugin->tables->exists($contract, $type)) {
                    $rebuild[] = $key;
                }
            }

            foreach ($rebuild as $key) {
                $plugin->tables->rebuild($contract, $contract->types[$key]);
            }
        }

        if ($sync->jsonEnabled()) {
            foreach ($old->tableTypes() as $key => $type) {
                if ($contract->type($key) === null) {
                    $plugin->json->deleteType($type);
                }
            }
            $plugin->json->writeContract($contract);
        }

        $plugin->contracts->record($contract, $note);
        $plugin->tables->writeMeta([
            'contract_hash' => $contract->hash(),
            'published_at' => (string)$contract->publishedAt,
            'craft_version' => Craft::$app->getVersion(),
            'dovetail_version' => (string)$plugin->getVersion(),
            'format' => (string)Contract::FORMAT,
        ]);

        // JSON files are always rewritten whole, so every type is refilled there; tables only
        // when they were just rebuilt.
        $toFill = $sync->jsonEnabled() ? array_keys($contract->tableTypes()) : $rebuild;

        $backfilled = [];
        if ($toFill !== []) {
            if ($queue && $plugin->getSettings()->useQueue) {
                Craft::$app->getQueue()->push(new BackfillJob(['typeKeys' => $toFill]));
            } else {
                foreach ($toFill as $key) {
                    $backfilled[$key] = $sync->backfill($contract, $contract->types[$key]);
                }
            }
        }

        Craft::info(sprintf(
            'Published contract %s: %d change(s), %d table(s) rebuilt, %d dropped.',
            $contract->shortHash(),
            count($changes),
            count($rebuild),
            count($dropped),
        ), Plugin::LOG_CATEGORY);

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
     * @param list<string>|null $typeKeys
     * @return array<string, int>
     */
    public function resync(?array $typeKeys = null, ?callable $progress = null): array
    {
        $plugin = Plugin::getInstance();
        $contract = $plugin->contracts->published();
        if ($contract === null) {
            return [];
        }

        $counts = [];
        foreach ($contract->tableTypes() as $key => $type) {
            if ($typeKeys !== null && !in_array($key, $typeKeys, true)) {
                continue;
            }
            $counts[$key] = $plugin->sync->backfill($contract, $type, $progress === null ? null : fn($done, $total) => $progress($key, $done, $total));
        }

        return $counts;
    }
}
