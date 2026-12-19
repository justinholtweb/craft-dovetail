<?php

namespace justinholtweb\dovetail\controllers;

use Craft;
use justinholtweb\dovetail\models\Settings;
use justinholtweb\dovetail\Plugin;
use yii\web\Response;

class SettingsController extends BaseController
{
    public function actionIndex(?Settings $settings = null): Response
    {
        $plugin = Plugin::getInstance();
        $settings ??= $plugin->getSettings();

        $sections = [];
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            $sections[] = ['label' => $section->name, 'value' => $section->handle];
        }

        $volumes = [];
        foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
            $volumes[] = ['label' => $volume->name, 'value' => $volume->handle];
        }

        return $this->renderTemplate('dovetail/settings/index', [
            'settings' => $settings,
            'allowAdminChanges' => Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
            'overrides' => array_keys(Craft::$app->getConfig()->getConfigFromFile('dovetail')),
            'sectionOptions' => $sections,
            'volumeOptions' => $volumes,
            'languages' => array_map(fn($class) => $class::displayName(), $plugin->generators->all()),
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(false);

        $plugin = Plugin::getInstance();
        $posted = $this->request->getBodyParam('settings', []);

        foreach (['sections', 'volumes'] as $key) {
            $value = $posted[$key] ?? '*';
            $posted[$key] = $value === '*' || $value === '' || $value === [] ? '*' : array_values(array_filter((array)$value));
        }

        $settings = new Settings();
        $settings->setAttributes(array_merge($plugin->getSettings()->toArray(), $posted), false);

        if (!$settings->validate()) {
            $this->setFailFlash(Craft::t('dovetail', 'Couldn’t save settings.'));
            Craft::$app->getUrlManager()->setRouteParams(['settings' => $settings]);
            return null;
        }

        if (!Craft::$app->getPlugins()->savePluginSettings($plugin, $settings->toArray())) {
            $this->setFailFlash(Craft::t('dovetail', 'Couldn’t save settings.'));
            return null;
        }

        $this->setSuccessFlash(Craft::t('dovetail', 'Settings saved. Publish again for section or asset changes to reach the contract.'));

        return $this->redirectToPostedUrl();
    }
}
