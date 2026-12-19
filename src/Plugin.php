<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail;

use CraftCms\Cms\Cp\Data\NavItem;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Events\ElementDeleted;
use CraftCms\Cms\Element\Events\ElementMovedInStructure;
use CraftCms\Cms\Element\Events\ElementRestored;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Element\Events\ElementSlugAndUriUpdated;
use CraftCms\Cms\Plugin\Plugin as BasePlugin;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Dovetail\Console\Commands\ContractCommand;
use JustinHoltWeb\Dovetail\Console\Commands\ExportCommand;
use JustinHoltWeb\Dovetail\Console\Commands\GenerateCommand;
use JustinHoltWeb\Dovetail\Console\Commands\PublishCommand;
use JustinHoltWeb\Dovetail\Console\Commands\SyncCommand;
use JustinHoltWeb\Dovetail\Console\Commands\SyncElementCommand;
use JustinHoltWeb\Dovetail\Generators\GeneratorInterface;
use JustinHoltWeb\Dovetail\Models\Settings;
use JustinHoltWeb\Dovetail\Services\ContractBuilder;
use JustinHoltWeb\Dovetail\Services\Contracts;
use JustinHoltWeb\Dovetail\Services\Generators;
use JustinHoltWeb\Dovetail\Services\JsonWriter;
use JustinHoltWeb\Dovetail\Services\Projector;
use JustinHoltWeb\Dovetail\Services\Publisher;
use JustinHoltWeb\Dovetail\Services\Sync;
use JustinHoltWeb\Dovetail\Services\TableWriter;
use Override;
use Throwable;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * Dovetail: a typed content contract for Craft, with generated Laravel Rust and Laravel Go models
 * and read-only tables (or JSON) to read the content through.
 *
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public string $schemaVersion = '1.0.0';

    /** Dovetail 5 has the same tables and settings keys. */
    public string $minVersionRequired = '5.0.0-beta.1';

    public bool $hasCpSection = true;

    public bool $hasCpSettings = true;

    protected array $commands = [
        ContractCommand::class,
        PublishCommand::class,
        ExportCommand::class,
        GenerateCommand::class,
        SyncCommand::class,
        SyncElementCommand::class,
    ];

    #[Override]
    protected static function createSettings(): Settings
    {
        return new Settings;
    }

    /** The plugin's settings, typed. */
    public static function settings(): Settings
    {
        /** @var self $plugin */
        $plugin = static::getInstance();

        return $plugin->getSettings();
    }

    public function register(): void
    {
        parent::register();

        $this->app->singleton(ContractBuilder::class);
        $this->app->singleton(Projector::class);
        $this->app->singleton(TableWriter::class);
        $this->app->singleton(JsonWriter::class);
        $this->app->singleton(Generators::class);
        // Holds pending syncs across the scoped services of one queue job.
        $this->app->singleton(Sync::class);
        // The draft is built once per request or job.
        $this->app->scoped(Contracts::class);
        $this->app->scoped(Publisher::class);
    }

    public function boot(): void
    {
        if ($this->getSettings()->autoSync) {
            $this->registerSync();
        }
    }

    /**
     * Entry and asset saves, deletes, restores, URI updates and structure moves all reach the
     * published rows. A failure here is logged and never stops the save it came from.
     */
    private function registerSync(): void
    {
        $touch = function (ElementInterface $element): void {
            try {
                $this->app->make(Sync::class)->touch($element);
            } catch (Throwable $e) {
                Log::error('Dovetail couldn’t queue a sync: '.$e->getMessage());
            }
        };

        Event::listen(ElementSaved::class, fn (ElementSaved $event) => $touch($event->element));
        Event::listen(ElementRestored::class, fn (ElementRestored $event) => $touch($event->element));
        Event::listen(ElementSlugAndUriUpdated::class, fn (ElementSlugAndUriUpdated $event) => $touch($event->element));
        Event::listen(ElementMovedInStructure::class, fn (ElementMovedInStructure $event) => $touch($event->element));

        Event::listen(ElementDeleted::class, function (ElementDeleted $event): void {
            try {
                $this->app->make(Sync::class)->forget($event->element);
            } catch (Throwable $e) {
                Log::error('Dovetail couldn’t remove a deleted element: '.$e->getMessage());
            }
        });

        // A long-running worker never reaches the end of its request: flush after each job.
        $flush = function (): void {
            $sync = $this->app->make(Sync::class);
            if ($sync->hasPending()) {
                $sync->flush();
            }
        };
        Event::listen(JobProcessed::class, $flush);
        Event::listen(JobFailed::class, $flush);
    }

    /**
     * Publishing reshapes tables and decides what a consuming app sees, so Dovetail is admin
     * territory, like Settings → Fields. Unlike field edits it doesn't need allowAdminChanges:
     * publishing on production after a deploy is the normal case.
     */
    #[Override]
    public function getCpNavItem(): NavItem|array|null
    {
        if (! currentUser()?->isAdmin()) {
            return null;
        }

        $item = parent::getCpNavItem();

        if (! $item instanceof NavItem) {
            return $item;
        }

        return $item->subnav([
            new NavItem()->label(t('Contract', category: 'dovetail'))->href('dovetail'),
            new NavItem()->label(t('Code', category: 'dovetail'))->href('dovetail/code'),
            new NavItem()->label(t('History', category: 'dovetail'))->href('dovetail/history'),
            new NavItem()->label(t('Settings', category: 'dovetail'))->href('settings/plugins/dovetail'),
        ]);
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): ?Ui
    {
        $sections = Sections::getAllSections()
            ->map(fn ($section) => ['label' => (string) $section->name, 'value' => (string) $section->handle])
            ->values()
            ->all();

        $volumes = Volumes::getAllVolumes()
            ->map(fn ($volume) => ['label' => (string) $volume->name, 'value' => (string) $volume->handle])
            ->values()
            ->all();

        $languages = [];
        foreach ($this->app->make(Generators::class)->all() as $handle => $class) {
            /** @var class-string<GeneratorInterface> $class */
            $languages[] = ['label' => $class::displayName(), 'value' => $handle];
        }

        return Ui::make([
            Heading::make('dovetail-publish', t('Publishing', category: 'dovetail'))
                ->description(t('Changes to sections or assets reach the contract the next time you publish it.', category: 'dovetail')),
            Field::make(t('Publish to', category: 'dovetail'), Choice::make('publishTo')->options([
                ['label' => t('Read-only tables', category: 'dovetail'), 'value' => Settings::PUBLISH_TABLES],
                ['label' => t('JSON files', category: 'dovetail'), 'value' => Settings::PUBLISH_JSON],
                ['label' => t('Both', category: 'dovetail'), 'value' => Settings::PUBLISH_BOTH],
            ]))->instructions(t('Tables are what generated Rust and Go models read. JSON files suit readers without database access, on small and medium sites.', category: 'dovetail')),
            Field::make(t('Sections', category: 'dovetail'), Choice::make('sections')->options($sections)->multiple()->allOption())
                ->instructions(t('Each entry type of each section gets its own table.', category: 'dovetail')),
            Field::make(t('Publish assets', category: 'dovetail'), Lightswitch::make('publishAssets'))
                ->instructions(t('A shared assets table, so the IDs in asset fields can be resolved to URLs and dimensions.', category: 'dovetail')),
            Field::make(t('Volumes', category: 'dovetail'), Choice::make('volumes')->options($volumes)->multiple()->allOption()),
            Field::make(t('JSON path', category: 'dovetail'), Text::make('jsonPath')->monospace())
                ->instructions(t('Where JSON files are written. Aliases and environment variables work. Keep it outside the web root unless the content is public anyway.', category: 'dovetail')),

            Heading::make('dovetail-sync', t('Sync', category: 'dovetail')),
            Field::make(t('Sync on save', category: 'dovetail'), Lightswitch::make('autoSync'))
                ->instructions(t('Re-publish entries and assets as they’re saved, moved and deleted.', category: 'dovetail')),
            Field::make(t('Use the queue', category: 'dovetail'), Lightswitch::make('useQueue'))
                ->instructions(t('Off, saves are synced before the response is sent.', category: 'dovetail')),

            Heading::make('dovetail-code', t('Generated code', category: 'dovetail')),
            Field::make(t('Default language', category: 'dovetail'), Choice::make('defaultLanguage')->options($languages))
                ->instructions(t('The Code screen opens on this one. Rust (Laravel Rust) is recommended.', category: 'dovetail')),
            Field::make(t('Go package', category: 'dovetail'), Text::make('goPackage')->monospace()),
        ]);
    }
}
