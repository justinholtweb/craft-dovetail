<?php

namespace justinholtweb\dovetail\controllers;

use justinholtweb\dovetail\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Generated code, to read in the CP or download.
 *
 * Code comes from the published contract, because that's what the tables hold. `?draft=1` shows
 * what the next publish would generate.
 */
class CodeController extends BaseController
{
    public function actionIndex(?string $language = null): Response
    {
        $plugin = Plugin::getInstance();
        $language ??= $plugin->getSettings()->defaultLanguage;
        $draft = (bool)$this->request->getQueryParam('draft');

        try {
            $generator = $plugin->generators->get($language);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException();
        }

        $contract = $draft ? $plugin->contracts->draft() : $plugin->contracts->published();

        return $this->renderTemplate('dovetail/code/index', [
            'language' => $language,
            'generators' => array_map(fn(string $class) => $class::displayName(), $plugin->generators->all()),
            'generator' => $generator,
            'contract' => $contract,
            'draft' => $draft,
            'code' => $contract !== null ? $generator->generate($contract) : null,
            'drifted' => $plugin->contracts->isDrifted(),
            'settings' => $plugin->getSettings(),
        ]);
    }

    public function actionDownload(string $language): Response
    {
        $plugin = Plugin::getInstance();

        try {
            $generator = $plugin->generators->get($language);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException();
        }

        $contract = $this->request->getQueryParam('draft') ? $plugin->contracts->draft() : $plugin->contracts->published();
        if ($contract === null) {
            throw new NotFoundHttpException('Nothing has been published yet.');
        }

        return $this->response->sendContentAsFile($generator->generate($contract), $generator->fileName(), [
            'mimeType' => 'text/plain',
        ]);
    }
}
