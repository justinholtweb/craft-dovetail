<?php

namespace justinholtweb\dovetail\controllers;

use Craft;
use justinholtweb\dovetail\contract\Contract;
use justinholtweb\dovetail\contract\ContractDiffer;
use justinholtweb\dovetail\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Every contract published, and what each one changed.
 */
class HistoryController extends BaseController
{
    public function actionIndex(): Response
    {
        $rows = Plugin::getInstance()->contracts->history(100);
        $users = [];
        foreach ($rows as $row) {
            if ($row['publishedById'] !== null && !isset($users[$row['publishedById']])) {
                $users[$row['publishedById']] = Craft::$app->getUsers()->getUserById($row['publishedById']);
            }
        }

        return $this->renderTemplate('dovetail/history/index', [
            'rows' => $rows,
            'users' => $users,
        ]);
    }

    public function actionDetail(int $id): Response
    {
        $contracts = Plugin::getInstance()->contracts;
        $contract = $contracts->byId($id);
        if ($contract === null) {
            throw new NotFoundHttpException();
        }

        // The one before it, to show what this publish changed.
        $previous = null;
        foreach ($contracts->history(500) as $row) {
            if ($row['id'] < $id) {
                $previous = $contracts->byId($row['id']);
                break;
            }
        }

        if ($this->request->getQueryParam('download')) {
            return $this->response->sendContentAsFile($contract->toJson(), "dovetail.contract.{$contract->shortHash()}.json", [
                'mimeType' => 'application/json',
            ]);
        }

        $changes = ContractDiffer::compare($previous ?? Contract::empty($contract->tablePrefix), $contract);

        return $this->renderTemplate('dovetail/history/detail', [
            'id' => $id,
            'contract' => $contract,
            'changes' => $changes,
            'tally' => ContractDiffer::tally($changes),
        ]);
    }
}
