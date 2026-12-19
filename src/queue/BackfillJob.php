<?php

namespace justinholtweb\dovetail\queue;

use Craft;
use craft\queue\BaseJob;
use justinholtweb\dovetail\Plugin;

/**
 * Fills freshly built tables (and JSON files) after a publish.
 */
class BackfillJob extends BaseJob
{
    /** @var list<string> */
    public array $typeKeys = [];

    public function execute($queue): void
    {
        $plugin = Plugin::getInstance();
        $contract = $plugin->contracts->published();
        if ($contract === null) {
            return;
        }

        $types = array_values(array_filter(array_map(fn($key) => $contract->type($key), $this->typeKeys)));
        $count = count($types);

        foreach ($types as $i => $type) {
            $plugin->sync->backfill($contract, $type, function(int $done, int $total) use ($queue, $i, $count, $type) {
                $fraction = ($i + ($total > 0 ? $done / $total : 1)) / max(1, $count);
                $this->setProgress($queue, $fraction, Craft::t('dovetail', '{type}: {done} of {total}', [
                    'type' => $type->name,
                    'done' => $done,
                    'total' => $total,
                ]));
            });
        }
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('dovetail', 'Filling Dovetail tables');
    }
}
