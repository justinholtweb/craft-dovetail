<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Http\Controllers;

use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Dovetail\Contract\Change;
use JustinHoltWeb\Dovetail\Contract\ContractDiffer;
use JustinHoltWeb\Dovetail\Contract\TableSchema;
use JustinHoltWeb\Dovetail\Jobs\BackfillJob;
use JustinHoltWeb\Dovetail\Plugin;
use JustinHoltWeb\Dovetail\Services\Contracts;
use JustinHoltWeb\Dovetail\Services\JsonWriter;
use JustinHoltWeb\Dovetail\Services\Publisher;
use JustinHoltWeb\Dovetail\Services\TableWriter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * The contract screen: what's published, what the live model would change, and the button.
 */
class ContractController
{
    use RespondsWithFlash;

    public function index(Contracts $contracts, TableWriter $tables, JsonWriter $json): CpScreenResponse
    {
        $settings = Plugin::settings();
        $published = $contracts->published();
        $draft = $contracts->draft();
        $changes = $contracts->pendingChanges();
        $shown = $published ?? $draft;

        $counts = [];
        if ($published !== null && $settings->publishesTables()) {
            foreach ($published->tableTypes() as $key => $type) {
                $counts[$key] = $tables->count($published, $type);
            }
        }

        $columns = [];
        foreach ($shown->tableTypes() as $key => $type) {
            $columns[$key] = TableSchema::columns($type);
        }

        $jsonFiles = null;
        if ($settings->publishesJson()) {
            try {
                $jsonFiles = $json->files();
            } catch (Throwable) {
                $jsonFiles = [];
            }
        }

        return new CpScreenResponse()
            ->title(t('Contract', category: 'dovetail'))
            ->contentTemplate('dovetail/_contract', [
                'published' => $published,
                'draft' => $draft,
                'shown' => $shown,
                'changes' => array_map(fn (Change $c) => $c->toArray(), $changes),
                'tally' => ContractDiffer::tally($changes),
                'counts' => $counts,
                'columns' => $columns,
                'meta' => $tables->readMeta(),
                'jsonFiles' => $jsonFiles,
                'settings' => $settings,
            ]);
    }

    public function publish(Request $request, Contracts $contracts, Publisher $publisher): Response
    {
        $breaking = ContractDiffer::tally($contracts->pendingChanges())[Change::BREAKING];

        if ($breaking > 0 && ! $request->boolean('confirmBreaking')) {
            return $this->asFailure(t('This publish has breaking changes. Tick the box to confirm you’ll regenerate code that reads these tables.', category: 'dovetail'));
        }

        try {
            $note = $request->string('note')->trim()->value();
            $result = $publisher->publish($note !== '' ? $note : null);
        } catch (Throwable $e) {
            Log::error('Dovetail couldn’t publish: '.$e->getMessage(), ['exception' => $e]);

            return $this->asFailure(t('Couldn’t publish: {message}', ['message' => $e->getMessage()], category: 'dovetail'));
        }

        $hash = $result['contract']->shortHash();

        return $this->asSuccess(
            $result['queued']
                ? t('Contract {hash} published. Tables are filling in the queue.', ['hash' => $hash], category: 'dovetail')
                : t('Contract {hash} published.', ['hash' => $hash], category: 'dovetail'),
            redirect: cp_url('dovetail'),
        );
    }

    public function resync(Contracts $contracts, Publisher $publisher): Response
    {
        $contract = $contracts->published();
        if ($contract === null) {
            return $this->asFailure(t('Publish a contract first.', category: 'dovetail'));
        }

        if (Plugin::settings()->useQueue) {
            BackfillJob::dispatch(array_keys($contract->tableTypes()));

            return $this->asSuccess(t('Refilling every published type in the queue.', category: 'dovetail'), redirect: cp_url('dovetail'));
        }

        $publisher->resync();

        return $this->asSuccess(t('Every published type was refilled.', category: 'dovetail'), redirect: cp_url('dovetail'));
    }

    /**
     * The contract as JSON: the published one, or the draft with `?draft=1`.
     */
    public function download(Request $request, Contracts $contracts): Response
    {
        $contract = $request->boolean('draft') ? $contracts->draft() : $contracts->published();
        abort_if($contract === null, 404, 'Nothing has been published yet.');

        return response($contract->toJson(), 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="dovetail.contract.json"',
        ]);
    }
}
