<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Http\Controllers;

use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Facades\Users;
use Illuminate\Http\Request;
use JustinHoltWeb\Dovetail\Contract\Change;
use JustinHoltWeb\Dovetail\Contract\Contract;
use JustinHoltWeb\Dovetail\Contract\ContractDiffer;
use JustinHoltWeb\Dovetail\Services\Contracts;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * Every contract published, and what each one changed.
 */
class HistoryController
{
    public function index(Contracts $contracts): CpScreenResponse
    {
        $rows = [];
        foreach ($contracts->history(100) as $row) {
            $user = $row['publishedById'] !== null ? Users::getUserById($row['publishedById']) : null;
            $rows[] = $row + ['by' => $user?->getFriendlyName()];
        }

        return new CpScreenResponse()
            ->title(t('History', category: 'dovetail'))
            ->contentTemplate('dovetail/_history', ['rows' => $rows]);
    }

    public function detail(Request $request, Contracts $contracts, int $id): CpScreenResponse|Response
    {
        $contract = $contracts->byId($id);
        abort_if($contract === null, 404);

        if ($request->boolean('download')) {
            return response($contract->toJson(), 200, [
                'Content-Type' => 'application/json',
                'Content-Disposition' => 'attachment; filename="dovetail.contract.'.$contract->shortHash().'.json"',
            ]);
        }

        // The one before it, to show what this publish changed.
        $previous = null;
        foreach ($contracts->history(500) as $row) {
            if ($row['id'] < $id) {
                $previous = $contracts->byId($row['id']);
                break;
            }
        }

        $changes = ContractDiffer::compare($previous ?? Contract::empty($contract->tablePrefix), $contract);

        return new CpScreenResponse()
            ->title(t('Contract {hash}', ['hash' => $contract->shortHash()], category: 'dovetail'))
            ->crumbs([['label' => t('History', category: 'dovetail'), 'url' => cp_url('dovetail/history')]])
            ->contentTemplate('dovetail/_history-detail', [
                'id' => $id,
                'contract' => $contract,
                'changes' => array_map(fn (Change $c) => $c->toArray(), $changes),
                'tally' => ContractDiffer::tally($changes),
            ]);
    }
}
