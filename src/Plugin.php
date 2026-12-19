<?php

namespace justinholtweb\dovetail;

use Craft;
use craft\base\Element;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\events\ElementEvent;
use craft\events\ModelEvent;
use craft\events\MoveElementEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\helpers\UrlHelper;
use craft\log\MonologTarget;
use craft\services\Elements;
use craft\services\Structures;
use craft\web\UrlManager;
use justinholtweb\dovetail\models\Settings;
use justinholtweb\dovetail\services\ContractBuilder;
use justinholtweb\dovetail\services\Contracts;
use justinholtweb\dovetail\services\Generators;
use justinholtweb\dovetail\services\JsonWriter;
use justinholtweb\dovetail\services\Projector;
use justinholtweb\dovetail\services\Publisher;
use justinholtweb\dovetail\services\Sync;
use justinholtweb\dovetail\services\TableWriter;
use Throwable;
use yii\base\Event;

/**
 * Dovetail: a typed content contract for Craft, with generated Laravel Rust and Laravel Go models
 * and read-only tables (or JSON) to read the content through.
 *
 * @property-read ContractBuilder $builder
 * @property-read Contracts $contracts
 * @property-read Generators $generators
 * @property-read Projector $projector
 * @property-read TableWriter $tables
 * @property-read JsonWriter $json
 * @property-read Sync $sync
 * @property-read Publisher $publisher
 *
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const LOG_CATEGORY = 'dovetail';

    public string $schemaVersion = '1.0.0';
    public bool $hasCpSection = true;
    public bool $hasCpSettings = true;

    public static function config(): array
    {
        return [
            'components' => [
                'builder' => ContractBuilder::class,
                'contracts' => Contracts::class,
                'generators' => Generators::class,
                'projector' => Projector::class,
                'tables' => TableWriter::class,
                'json' => JsonWriter::class,
                'sync' => Sync::class,
                'publisher' => Publisher::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        $this->registerLogging();
        $this->registerCpUrlRules();

        if ($this->getSettings()->autoSync) {
            $this->registerSync();
        }
    }

    private function registerLogging(): void
    {
        Craft::getLogger()->dispatcher->targets[] = new MonologTarget([
            'name' => self::LOG_CATEGORY,
            'categories' => [self::LOG_CATEGORY],
            'logContext' => false,
            'allowLineBreaks' => true,
            'maxFiles' => 10,
        ]);
    }

    /**
     * Entry and asset saves, deletes, restores and structure moves all reach the published rows.
     * A failure here is logged and never stops the save it came from.
     */
    private function registerSync(): void
    {
        $touch = function(ElementEvent|MoveElementEvent|ModelEvent $event): void {
            $element = $event instanceof ModelEvent ? $event->sender : $event->element;
            if (!$element instanceof Element) {
                return;
            }
            try {
                $this->sync->touch($element);
            } catch (Throwable $e) {
                Craft::error('Dovetail couldn’t queue a sync: ' . $e->getMessage(), self::LOG_CATEGORY);
            }
        };

        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, $touch);
        Event::on(Elements::class, Elements::EVENT_AFTER_RESTORE_ELEMENT, $touch);
        Event::on(Elements::class, Elements::EVENT_AFTER_UPDATE_SLUG_AND_URI, $touch);
        Event::on(Structures::class, Structures::EVENT_AFTER_MOVE_ELEMENT, $touch);

        Event::on(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, function(ElementEvent $event): void {
            try {
                $this->sync->forget($event->element);
            } catch (Throwable $e) {
                Craft::error('Dovetail couldn’t remove a deleted element: ' . $e->getMessage(), self::LOG_CATEGORY);
            }
        });
    }

    /**
     * Publishing reshapes tables and decides what a consuming app sees, so Dovetail is admin
     * territory, like Settings → Fields. Unlike field edits it doesn't need allowAdminChanges:
     * publishing on production after a deploy is the normal case.
     */
    public function getCpNavItem(): ?array
    {
        if (!Craft::$app->getUser()->getIsAdmin()) {
            return null;
        }

        $item = parent::getCpNavItem();
        $item['subnav'] = [
            'contract' => ['label' => Craft::t('dovetail', 'Contract'), 'url' => 'dovetail'],
            'code' => ['label' => Craft::t('dovetail', 'Code'), 'url' => 'dovetail/code'],
            'history' => ['label' => Craft::t('dovetail', 'History'), 'url' => 'dovetail/history'],
            'settings' => ['label' => Craft::t('dovetail', 'Settings'), 'url' => 'dovetail/settings'],
        ];

        return $item;
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('dovetail/settings'));
    }

    private function registerCpUrlRules(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules['dovetail'] = 'dovetail/contract/index';
            $event->rules['dovetail/code'] = 'dovetail/code/index';
            $event->rules['dovetail/code/<language:[a-z0-9-]+>'] = 'dovetail/code/index';
            $event->rules['dovetail/history'] = 'dovetail/history/index';
            $event->rules['dovetail/history/<id:\d+>'] = 'dovetail/history/detail';
            $event->rules['dovetail/settings'] = 'dovetail/settings/index';
        });
    }
}
