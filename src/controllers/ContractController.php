<?php

namespace justinholtweb\dovetail\controllers;

use Craft;
use justinholtweb\dovetail\contract\ContractDiffer;
use justinholtweb\dovetail\contract\TableSchema;
use justinholtweb\dovetail\Plugin;
use Throwable;
use yii\web\Response;

/**
 * The contract screen: what's published, what the live model would change, and the button.
 */
class ContractController extends BaseController
{
    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();
        $published = $plugin->contracts->published();
        $draft = $plugin->contracts->draft();
        $changes = $plugin->contracts->pendingChanges();
        $shown = $published ?? $draft;

        $counts = [];
        if ($published !== null && $plugin->sync->tablesEnabled()) {
            foreach ($published->tableTypes() as $key => $type) {
                $counts[$key] = $plugin->tables->count($published, $type);
            }
        }

        $columns = [];
        foreach ($shown->tableTypes() as $key => $type) {
            $columns[$key] = TableSchema::columns($type);
        }

        return $this->renderTemplate('dovetail/contract/index', [
            'published' => $published,
            'draft' => $draft,
            'shown' => $shown,
            'changes' => $changes,
            'tally' => ContractDiffer::tally($changes),
            'counts' => $counts,
            'columns' => $columns,
            'meta' => $plugin->tables->readMeta(),
            'jsonFiles' => $plugin->sync->jsonEnabled() ? $plugin->json->files() : null,
            'settings' => $plugin->getSettings(),
        ]);
    }

    public function actionPublish(): ?Response
    {
        $this->requirePostRequest();

        $plugin = Plugin::getInstance();
        $changes = $plugin->contracts->pendingChanges();
        $breaking = ContractDiffer::tally($changes)['breaking'];

        if ($breaking > 0 && !$this->request->getBodyParam('confirmBreaking')) {
            $this->setFailFlash(Craft::t('dovetail', 'This publish has breaking changes. Tick the box to confirm you’ll regenerate code that reads these tables.'));
            return null;
        }

        try {
            $result = $plugin->publisher->publish($this->request->getBodyParam('note') ?: null);
        } catch (Throwable $e) {
            Craft::$app->getErrorHandler()->logException($e);
            $this->setFailFlash(Craft::t('dovetail', 'Couldn’t publish: {message}', ['message' => $e->getMessage()]));
            return null;
        }

        $this->setSuccessFlash($result['queued']
            ? Craft::t('dovetail', 'Contract {hash} published. Tables are filling in the queue.', ['hash' => $result['contract']->shortHash()])
            : Craft::t('dovetail', 'Contract {hash} published.', ['hash' => $result['contract']->shortHash()]));

        return $this->redirectToPostedUrl();
    }

    public function actionResync(): ?Response
    {
        $this->requirePostRequest();

        $plugin = Plugin::getInstance();
        $contract = $plugin->contracts->published();
        if ($contract === null) {
            $this->setFailFlash(Craft::t('dovetail', 'Publish a contract first.'));
            return null;
        }

        if ($plugin->getSettings()->useQueue) {
            Craft::$app->getQueue()->push(new \justinholtweb\dovetail\queue\BackfillJob([
                'typeKeys' => array_keys($contract->tableTypes()),
            ]));
            $this->setSuccessFlash(Craft::t('dovetail', 'Refilling every published type in the queue.'));
        } else {
            $plugin->publisher->resync();
            $this->setSuccessFlash(Craft::t('dovetail', 'Every published type was refilled.'));
        }

        return $this->redirectToPostedUrl();
    }

    /**
     * The contract as JSON: the published one, or the draft with `?draft=1`.
     */
    public function actionDownload(): Response
    {
        $plugin = Plugin::getInstance();
        $contract = $this->request->getQueryParam('draft') ? $plugin->contracts->draft() : $plugin->contracts->published();

        if ($contract === null) {
            throw new \yii\web\NotFoundHttpException('Nothing has been published yet.');
        }

        return $this->response->sendContentAsFile($contract->toJson(), 'dovetail.contract.json', [
            'mimeType' => 'application/json',
        ]);
    }
}
