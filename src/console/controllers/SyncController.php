<?php

namespace justinholtweb\dovetail\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use justinholtweb\dovetail\Plugin;
use yii\console\ExitCode;

/**
 * Refills published tables and JSON files.
 *
 *     php craft dovetail/sync                       every published type
 *     php craft dovetail/sync --type=blog.article   one type
 *     php craft dovetail/sync/element 42            one entry or asset
 */
class SyncController extends Controller
{
    public $defaultAction = 'all';

    /** Comma-separated type keys, such as blog.article,assets. */
    public ?string $type = null;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), $actionID === 'all' ? ['type'] : []);
    }

    public function actionAll(): int
    {
        $plugin = Plugin::getInstance();
        if ($plugin->contracts->published() === null) {
            $this->stderr("Nothing published yet.\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $keys = $this->type !== null ? array_map('trim', explode(',', $this->type)) : null;
        $counts = $plugin->publisher->resync($keys, function(string $key, int $done, int $total) {
            $this->stdout("\r  {$key}: {$done}/{$total}   ");
        });
        $this->stdout("\n");

        foreach ($counts as $key => $count) {
            $this->stdout("{$key}: {$count} element(s)\n", Console::FG_GREEN);
        }

        return ExitCode::OK;
    }

    public function actionElement(int $id): int
    {
        $touched = Plugin::getInstance()->sync->syncNow([$id]);
        $this->stdout($touched === [] ? "Element {$id} isn’t published.\n" : "Synced element {$id} into " . implode(', ', $touched) . ".\n");

        return ExitCode::OK;
    }
}
