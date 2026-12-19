<?php

/**
 * Integration checks for Dovetail on a real Craft 6 install (the shared plugin-testing-craft6
 * harness, MySQL). The Craft 6 counterpart of the Craft 5 line's tests/integration/check.php.
 *
 * Builds its own content model through Craft's services (Archie has no Craft 6 port), plus a
 * second site `dovetailfr`, runs the checks, then removes everything it created. Starts by
 * removing anything a previous, interrupted run left behind. Run it under the harness lock:
 *
 *     bin/harness-lock ddev exec php /var/www/ports/craft-dovetail/tests/Harness/check.php
 */

declare(strict_types=1);

use CraftCms\Ckeditor\Field;
use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Validation\AssetRules;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Assets;
use CraftCms\Cms\Field\Checkboxes;
use CraftCms\Cms\Field\Color;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Date;
use CraftCms\Cms\Field\Dropdown;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Field\Lightswitch;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Money;
use CraftCms\Cms\Field\Number;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\Table;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\LayoutElements\Entries\EntryTitleField;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Data\SectionSiteSettings;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Facades\Drafts;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Folders;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JustinHoltWeb\Dovetail\Contract\Change;
use JustinHoltWeb\Dovetail\Contract\Kind;
use JustinHoltWeb\Dovetail\Plugin;
use JustinHoltWeb\Dovetail\Services\Contracts;
use JustinHoltWeb\Dovetail\Services\Generators;
use JustinHoltWeb\Dovetail\Services\JsonWriter;
use JustinHoltWeb\Dovetail\Services\Publisher;
use JustinHoltWeb\Dovetail\Services\Sync;
use JustinHoltWeb\Dovetail\Services\TableWriter;

$root = getenv('HARNESS_ROOT') ?: '/var/www/html';
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$passed = 0;
$failed = 0;
function check(string $label, bool $ok, mixed $detail = null): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  ok    {$label}\n";
    } else {
        $failed++;
        echo "  FAIL  {$label}".($detail !== null ? ' — '.json_encode($detail, JSON_UNESCAPED_SLASHES) : '')."\n";
    }
}

/** @return array<string, mixed>|null */
function row(string $table, int $elementId, string $site = 'default'): ?array
{
    $row = DB::table($table)->where('element_id', $elementId)->where('site', $site)->first();
    if ($row === null) {
        return null;
    }
    $row = (array) $row;
    foreach ($row as $k => $v) {
        if (is_string($v) && $v !== '' && ($v[0] === '[' || $v[0] === '{')) {
            $decoded = json_decode($v, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $row[$k] = $decoded;
            }
        }
    }

    return $row;
}

function jsonType(string $table, string $column, int $elementId): ?string
{
    $value = DB::selectOne("select json_type(`{$column}`) as t from `{$table}` where element_id = ? limit 1", [$elementId]);

    return $value?->t;
}

/** Removes everything this script creates, whether or not a previous run finished. */
function cleanup(): void
{
    $section = Sections::getSectionByHandle('dvtNews');
    if ($section) {
        foreach (Entry::find()->sectionId($section->id)->site('*')->unique()->status(null)->all() as $entry) {
            Elements::deleteElement($entry, true);
        }
        Sections::deleteSection($section);
    }
    foreach (['dvtArticle', 'dvtBrief', 'dvtGallery', 'dvtTextBlock', 'dvtNote'] as $handle) {
        if ($type = EntryTypes::getEntryTypeByHandle($handle)) {
            EntryTypes::deleteEntryType($type);
        }
    }
    foreach (Fields::getAllFields() as $field) {
        if (str_starts_with((string) $field->handle, 'dvt')) {
            Fields::deleteField($field);
        }
    }
    if ($volume = Volumes::getVolumeByHandle('dvtImages')) {
        foreach (Asset::find()->volumeId($volume->id)->site('*')->unique()->status(null)->all() as $asset) {
            Elements::deleteElement($asset, true);
        }
        Volumes::deleteVolume($volume);
    }
    @rmdir(storage_path('app/public/dovetail-check'));
    if ($fr = Sites::getSiteByHandle('dovetailfr', true)) {
        Sites::deleteSite($fr);
    }
}

function field(FieldInterface $field): FieldInterface
{
    Fields::saveField($field) || throw new RuntimeException("field {$field->handle}: ".json_encode($field->errors()->getMessages()));

    return $field;
}

/** @param list<FieldInterface> $fields */
function entryType(string $handle, string $name, array $fields, bool $title): EntryType
{
    $layout = new FieldLayout(['type' => Entry::class]);
    $elements = $title ? [new EntryTitleField] : [];
    foreach ($fields as $f) {
        $elements[] = new CustomField($f);
    }
    $layout->setTabs([['name' => 'Content', 'elements' => $elements]]);
    $type = new EntryType(['name' => $name, 'handle' => $handle, 'hasTitleField' => $title]);
    $type->setFieldLayout($layout);
    EntryTypes::saveEntryType($type) || throw new RuntimeException("entry type {$handle}: ".json_encode($type->errors()->getMessages()));

    return $type;
}

cleanup();

$plugin = Plugin::getInstance();
$settings = Plugin::settings();
$settings->useQueue = false;
$settings->publishTo = 'tables';
$contracts = app(Contracts::class);
$publisher = app(Publisher::class);
$sync = app(Sync::class);
$tables = app(TableWriter::class);
$created = [];

echo "Fixture\n";
$default = Sites::getPrimarySite();
$fr = new Site;
$fr->groupId = $default->groupId;
$fr->name = 'Dovetail Français';
$fr->handle = 'dovetailfr';
$fr->language = 'fr-FR';
$fr->hasUrls = true;
$fr->baseUrl = rtrim((string) $default->getBaseUrl(), '/').'/dovetailfr/';
$fr->enabled = true;
check('second site saves', Sites::saveSite($fr), $fr->errors()->getMessages());

$volume = new Volume(['name' => 'Dovetail images', 'handle' => 'dvtImages', 'disk' => 'public', 'subpath' => 'dovetail-check']);
check('temporary volume saves', Volumes::saveVolume($volume), $volume->errors()->getMessages());
$png = tempnam(sys_get_temp_dir(), 'dvt').'.png';
// A 3×2 PNG, so width and height can be checked.
$img = imagecreatetruecolor(3, 2);
imagepng($img, $png);
$asset = new Asset;
$asset->ruleset->useScenario(AssetRules::SCENARIO_CREATE);
$asset->tempFilePath = $png;
$asset->setFilename('dovetail-pixel.png');
$asset->newFolderId = Folders::getRootFolderByVolumeId($volume->id)?->id;
$asset->setVolumeId($volume->id);
$asset->avoidFilenameConflicts = true;
check('test asset saves', Elements::saveElement($asset), $asset->errors()->getMessages());

$caption = field(new PlainText(['name' => 'Caption', 'handle' => 'dvtCaption']));
$note = entryType('dvtNote', 'Note', [$caption], false);
$inner = field(new Matrix(['name' => 'Inner blocks', 'handle' => 'dvtInner', 'entryTypes' => [$note->uid]]));
$rich = field(new Field(['name' => 'Rich', 'handle' => 'dvtRich']));
$switch = field(new Lightswitch(['name' => 'Switch', 'handle' => 'dvtSwitch']));
$image = field(new Assets(['name' => 'Image', 'handle' => 'dvtImage', 'sources' => '*']));
$textBlock = entryType('dvtTextBlock', 'Text block', [$rich, $switch], false);
$gallery = entryType('dvtGallery', 'Gallery', [$image, $inner], false);
$body = field(new Matrix(['name' => 'Body', 'handle' => 'dvtBody', 'entryTypes' => [$textBlock->uid, $gallery->uid]]));
$text = field(new PlainText(['name' => 'Text', 'handle' => 'dvtText']));
$article = entryType('dvtArticle', 'Article', [
    $text,
    field(new Number(['name' => 'Count', 'handle' => 'dvtInt', 'decimals' => 0])),
    field(new Number(['name' => 'Ratio', 'handle' => 'dvtFloat', 'decimals' => 2])),
    $switch,
    field(new Date(['name' => 'When', 'handle' => 'dvtDate', 'showTime' => true])),
    field(new Dropdown(['name' => 'Dropdown', 'handle' => 'dvtDropdown', 'options' => [['label' => 'Red', 'value' => 'red'], ['label' => 'Blue', 'value' => 'blue']]])),
    field(new Checkboxes(['name' => 'Checks', 'handle' => 'dvtChecks', 'options' => [['label' => 'One', 'value' => 'one'], ['label' => 'Two', 'value' => 'two'], ['label' => 'Three', 'value' => 'three']]])),
    field(new Color(['name' => 'Color', 'handle' => 'dvtColor', 'allowCustomColors' => true])),
    field(new Table(['name' => 'Table', 'handle' => 'dvtTable', 'columns' => [
        'col1' => ['heading' => 'Key', 'handle' => 'key', 'type' => 'singleline'],
        'col2' => ['heading' => 'Value', 'handle' => 'value', 'type' => 'number'],
    ]])),
    field(new Link(['name' => 'Link', 'handle' => 'dvtLink', 'types' => ['url', 'entry']])),
    field(new Money(['name' => 'Price', 'handle' => 'dvtMoney', 'currency' => 'USD'])),
    $image,
    field(new Entries(['name' => 'Related', 'handle' => 'dvtRelated', 'sources' => '*'])),
    $rich,
    $body,
], true);
$briefType = entryType('dvtBrief', 'Brief', [$text], true);

$section = new Section([
    'name' => 'Dovetail News',
    'handle' => 'dvtNews',
    'type' => SectionType::Channel,
    'siteSettings' => array_map(fn (Site $site) => new SectionSiteSettings([
        'siteId' => $site->id,
        'enabledByDefault' => true,
        'hasUrls' => true,
        'uriFormat' => 'dvt-news/{slug}',
        'template' => null,
    ]), [$default, $fr]),
]);
$section->setEntryTypes([$article, $briefType]);
check('fixture section saves', Sections::saveSection($section), $section->errors()->getMessages());

echo "Contract\n";
$draft = $contracts->draft(true);
$type = $draft->typeFor('dvtNews', 'dvtArticle');
check('the fixture’s article type is in the draft', $type !== null);
$expected = [
    'dvtText' => Kind::TEXT, 'dvtInt' => Kind::INTEGER, 'dvtFloat' => Kind::FLOAT, 'dvtSwitch' => Kind::BOOLEAN,
    'dvtDate' => Kind::DATE, 'dvtDropdown' => Kind::OPTION, 'dvtChecks' => Kind::OPTIONS, 'dvtColor' => Kind::COLOR,
    'dvtTable' => Kind::TABLE, 'dvtLink' => Kind::LINK, 'dvtMoney' => Kind::MONEY, 'dvtImage' => Kind::RELATION,
    'dvtRelated' => Kind::RELATION, 'dvtRich' => Kind::RICH_TEXT, 'dvtBody' => Kind::BLOCKS,
];
$kinds = array_map(fn ($f) => $f->kind, $type?->fields ?? []);
check('every field has the kind it should', $kinds === $expected, array_diff_assoc($expected, $kinds));
check('names, table and columns', $type?->name === 'DvtNewsDvtArticle' && $type->table === 'dovetail_dvt_news_dvt_article' && $type->field('dvtFloat')?->column === 'dvt_float', [$type?->name, $type?->table]);
check('relation targets', $type?->field('dvtImage')?->target === Kind::TARGET_ASSETS && $type->field('dvtRelated')?->target === Kind::TARGET_ENTRIES);
$bodyDef = $type?->field('dvtBody');
check('the Matrix field lists both block types', $bodyDef?->blocks === ['block:dvtTextBlock', 'block:dvtGallery'] && $bodyDef->blockEnum === 'DvtNewsDvtArticleDvtBody', $bodyDef?->toArray());
$galleryDef = $draft->type('block:dvtGallery');
check('nested Matrix inside a block type', $galleryDef?->field('dvtInner')?->kind === Kind::BLOCKS && $galleryDef->field('dvtInner')->blocks === ['block:dvtNote']);
check('block fields keep their handles as JSON keys', $draft->type('block:dvtTextBlock')?->field('dvtRich')?->column === 'dvtRich');
check('section type is read from the enum', $type?->sectionType === 'channel', $type?->sectionType);

$mine = array_values(array_filter($contracts->pendingChanges(), fn (Change $c) => str_starts_with($c->type, 'dvtNews.') || str_starts_with($c->type, 'block:dvt')));
check('pending changes list the new types as additive', $mine !== [] && ! array_filter($mine, fn (Change $c) => $c->severity === Change::BREAKING), array_map(fn ($c) => $c->message, $mine));

echo "Publish\n";
$result = $publisher->publish('harness: fixture', false);
$contract = $result['contract'];
$table = (string) $contract->typeFor('dvtNews', 'dvtArticle')?->table;
$briefTable = (string) $contract->typeFor('dvtNews', 'dvtBrief')?->table;
check('article table created', Schema::hasTable($table));
check('nothing left pending', $contracts->pendingChanges(true) === [], array_map(fn ($c) => $c->message, $contracts->pendingChanges()));
check('meta holds the contract hash', ($tables->readMeta()['contract_hash'] ?? null) === $contract->hash());
$columns = Schema::getColumnListing($table);
check('columns follow the contract', array_slice($columns, 18) === array_map(fn ($f) => $f->column, array_values($type->fields)), array_slice($columns, 18));

echo "Entries\n";
$admin = User::find()->admin()->one();

$brief = new Entry(['sectionId' => $section->id, 'typeId' => $briefType->id, 'siteId' => $default->id, 'title' => 'Dovetail brief']);
$brief->setAuthorIds([$admin->id]);
$brief->setFieldValue('dvtText', 'brief text');
Elements::saveElement($brief);
$created[] = $brief->id;

$entry = new Entry(['sectionId' => $section->id, 'typeId' => $article->id, 'siteId' => $default->id, 'title' => 'Dovetail article', 'slug' => 'dovetail-article-'.bin2hex(random_bytes(3))]);
$entry->setAuthorIds([$admin->id]);
$entry->setFieldValues([
    'dvtText' => 'Hello “Rust”',
    'dvtInt' => 42,
    'dvtFloat' => 3.25,
    'dvtSwitch' => true,
    'dvtDate' => new DateTime('2026-07-04 15:30:00', new DateTimeZone('America/New_York')),
    'dvtDropdown' => 'blue',
    'dvtChecks' => ['one', 'three'],
    'dvtColor' => '#d77d2b',
    'dvtTable' => [['col1' => 'width', 'col2' => 300], ['col1' => 'height', 'col2' => 250]],
    'dvtLink' => ['type' => 'url', 'value' => 'https://laravel.com/rust'],
    'dvtMoney' => ['value' => '19.99', 'currency' => 'USD'],
    'dvtImage' => $asset ? [$asset->id] : [],
    'dvtRelated' => [$brief->id],
    'dvtRich' => '<p>Rich <strong>text</strong></p>',
    'dvtBody' => [
        'entries' => [
            'new1' => ['type' => 'dvtTextBlock', 'fields' => ['dvtRich' => '<p>Block one</p>', 'dvtSwitch' => true]],
            'new2' => ['type' => 'dvtGallery', 'fields' => [
                'dvtImage' => $asset ? [$asset->id] : [],
                'dvtInner' => ['sortOrder' => ['new1'], 'entries' => ['new1' => ['type' => 'dvtNote', 'fields' => ['dvtCaption' => 'inner caption']]]],
            ]],
        ],
        'sortOrder' => ['new1', 'new2'],
    ],
]);
$saved = Elements::saveElement($entry);
check('article saves', $saved, $entry->errors()->getMessages());
$created[] = $entry->id;
$sync->flush();

$row = row($table, (int) $entry->id) ?? [];
check('row written on save', $row !== []);
check('title, slug, status', ($row['title'] ?? null) === 'Dovetail article' && ($row['status'] ?? null) === 'live' && str_starts_with((string) ($row['slug'] ?? ''), 'dovetail-article-'), [$row['title'] ?? null, $row['status'] ?? null]);
check('uri and url', ($row['uri'] ?? null) === 'dvt-news/'.($row['slug'] ?? '') && str_ends_with((string) ($row['url'] ?? ''), '/dvt-news/'.($row['slug'] ?? '')), [$row['uri'] ?? null, $row['url'] ?? null]);
check('author ids', ($row['author_ids'] ?? null) === [$admin->id], $row['author_ids'] ?? null);
check('text', ($row['dvt_text'] ?? null) === 'Hello “Rust”');
check('integer', (int) ($row['dvt_int'] ?? 0) === 42);
check('float', abs((float) ($row['dvt_float'] ?? 0) - 3.25) < 0.0001);
check('boolean', (int) ($row['dvt_switch'] ?? 0) === 1);
check('date stored as UTC', ($row['dvt_date'] ?? null) === '2026-07-04 19:30:00', $row['dvt_date'] ?? null);
check('dropdown', ($row['dvt_dropdown'] ?? null) === 'blue');
check('checkboxes', ($row['dvt_checks'] ?? null) === ['one', 'three'], $row['dvt_checks'] ?? null);
check('color', strtolower((string) ($row['dvt_color'] ?? '')) === '#d77d2b', $row['dvt_color'] ?? null);
check('table rows by column handle', in_array($row['dvt_table'] ?? null, [[['key' => 'width', 'value' => 300], ['key' => 'height', 'value' => 250]], [['key' => 'width', 'value' => '300'], ['key' => 'height', 'value' => '250']]], true), $row['dvt_table'] ?? null);
check('link', ($row['dvt_link']['type'] ?? null) === 'url' && ($row['dvt_link']['url'] ?? null) === 'https://laravel.com/rust', $row['dvt_link'] ?? null);
check('money in minor units', ($row['dvt_money'] ?? null) === ['amount' => '1999', 'currency' => 'USD'], $row['dvt_money'] ?? null);
check('asset relation', ($row['dvt_image'] ?? null) === [$asset->id], $row['dvt_image'] ?? null);
$assetsTable = (string) $contract->assetType()?->table;
$assetRow = row($assetsTable, (int) $asset->id);
check('the asset is in the assets table', $assetRow !== null && $assetRow['volume'] === 'dvtImages' && $assetRow['filename'] === 'dovetail-pixel.png' && (int) $assetRow['width'] === 3 && (int) $assetRow['height'] === 2 && $assetRow['kind'] === 'image', $assetRow);
check('entry relation', ($row['dvt_related'] ?? null) === [$brief->id], $row['dvt_related'] ?? null);
check('rich text', ($row['dvt_rich'] ?? null) === '<p>Rich <strong>text</strong></p>', $row['dvt_rich'] ?? null);
check('JSON columns hold JSON, not strings', jsonType($table, 'dvt_body', (int) $entry->id) === 'ARRAY' && jsonType($table, 'dvt_money', (int) $entry->id) === 'OBJECT', [jsonType($table, 'dvt_body', (int) $entry->id), jsonType($table, 'dvt_money', (int) $entry->id)]);

$blocks = $row['dvt_body'] ?? null;
check('two blocks in order', is_array($blocks) && count($blocks) === 2 && $blocks[0]['type'] === 'dvtTextBlock' && $blocks[1]['type'] === 'dvtGallery', $blocks);
check('block fields keyed by handle', ($blocks[0]['dvtRich'] ?? null) === '<p>Block one</p>' && ($blocks[0]['dvtSwitch'] ?? null) === true, $blocks[0] ?? null);
check('nested Matrix inside a block', ($blocks[1]['dvtInner'][0]['type'] ?? null) === 'dvtNote' && ($blocks[1]['dvtInner'][0]['dvtCaption'] ?? null) === 'inner caption', $blocks[1] ?? null);
check('block ids are the nested entries’ ids', is_int($blocks[0]['id'] ?? null) && $blocks[0]['id'] > 0);

$second = row($table, (int) $entry->id, 'dovetailfr');
check('a row per site', $second !== null && (int) $second['site_id'] === $fr->id, $second['site'] ?? null);

echo "Sync\n";
$nested = Entry::find()->ownerId($entry->id)->fieldId($body->id)->siteId($default->id)->type('dvtTextBlock')->one();
$nested?->setFieldValue('dvtRich', '<p>Edited block</p>');
$nested && Elements::saveElement($nested);
$sync->flush();
$row = row($table, (int) $entry->id) ?? [];
check('saving a nested entry resyncs its owner', ($row['dvt_body'][0]['dvtRich'] ?? null) === '<p>Edited block</p>', $row['dvt_body'][0] ?? null);

$frEntry = Entry::find()->id($entry->id)->siteId($fr->id)->status(null)->one();
$frEntry->enabledForSite = false;
Elements::saveElement($frEntry);
$sync->flush();
check('disabled in one site: that row goes', row($table, (int) $entry->id, 'dovetailfr') === null);
check('…and the other site’s stays', row($table, (int) $entry->id) !== null);

$future = new Entry(['sectionId' => $section->id, 'typeId' => $briefType->id, 'siteId' => $default->id, 'title' => 'Scheduled', 'postDate' => new DateTime('+10 days')]);
$future->setAuthorIds([$admin->id]);
Elements::saveElement($future);
$created[] = $future->id;
$sync->flush();
check('future entries are published as pending', (row($briefTable, (int) $future->id)['status'] ?? null) === 'pending');

$disabled = new Entry(['sectionId' => $section->id, 'typeId' => $briefType->id, 'siteId' => $default->id, 'title' => 'Off', 'enabled' => false]);
$disabled->setAuthorIds([$admin->id]);
Elements::saveElement($disabled);
$created[] = $disabled->id;
$sync->flush();
check('disabled entries are not published', row($briefTable, (int) $disabled->id) === null);

$draftEntry = Drafts::createDraft(Entry::find()->id($brief->id)->one(), $admin->id);
$draftEntry->title = 'Draft title';
Elements::saveElement($draftEntry);
$sync->flush();
check('drafts never reach the table', (row($briefTable, (int) $brief->id)['title'] ?? null) === 'Dovetail brief');
Elements::deleteElement($draftEntry, true);

Elements::deleteElement($future);
check('deleting removes rows straight away', row($briefTable, (int) $future->id) === null);

// Moving an entry to the other entry type takes its row out of the old type's table.
$moved = new Entry(['sectionId' => $section->id, 'typeId' => $briefType->id, 'siteId' => $default->id, 'title' => 'Mover']);
$moved->setAuthorIds([$admin->id]);
Elements::saveElement($moved);
$created[] = $moved->id;
$sync->flush();
$moved = Entry::find()->id($moved->id)->one();
$moved->setTypeId($article->id);
Elements::saveElement($moved);
$sync->flush();
check('changing entry type moves the row between tables', row($briefTable, (int) $moved->id) === null && row($table, (int) $moved->id) !== null);

echo "Model changes\n";
$extra = new PlainText(['name' => 'Dovetail extra', 'handle' => 'dvtExtra']);
check('test field saves', Fields::saveField($extra), $extra->errors()->getMessages());
$briefType = EntryTypes::getEntryTypeByHandle('dvtBrief');
$layout = new FieldLayout(['type' => Entry::class]);
$layout->setTabs([['name' => 'Content', 'elements' => [new EntryTitleField, new CustomField($extra)]]]);
$briefType->setFieldLayout($layout);
check('brief type saves with the new layout', EntryTypes::saveEntryType($briefType), $briefType->errors()->getMessages());

$byField = [];
foreach ($contracts->pendingChanges(true) as $c) {
    if ($c->type === 'dvtNews.dvtBrief') {
        $byField[$c->field] = $c->severity;
    }
}
check('a new field is additive', ($byField['dvtExtra'] ?? null) === Change::ADDITIVE, $byField);
check('a removed field is breaking', ($byField['dvtText'] ?? null) === Change::BREAKING, $byField);
check('the live table is untouched until publish', in_array('dvt_text', Schema::getColumnListing($briefTable), true));

$result = $publisher->publish('harness: brief change', false);
$columns = Schema::getColumnListing($briefTable);
check('republish rebuilds the changed table', in_array('dvtNews.dvtBrief', $result['rebuilt'], true) && in_array('dvt_extra', $columns, true) && ! in_array('dvt_text', $columns, true), $columns);
$refilled = row($briefTable, (int) $brief->id);
check('…refills it with the new column', $refilled !== null && array_key_exists('dvt_extra', $refilled) && $refilled['title'] === 'Dovetail brief', $refilled);
check('…and leaves unchanged tables alone', ! in_array('dvtNews.dvtArticle', $result['rebuilt'], true));

echo "Generated code\n";
$generators = app(Generators::class);
$rust = $generators->get('rust')->generate($result['contract']);
$go = $generators->get('go')->generate($result['contract']);
check('Rust model for the article', str_contains($rust, 'pub struct DvtNewsDvtArticle {') && str_contains($rust, 'pub dvt_body: Json<Vec<DvtNewsDvtArticleDvtBody>>,'));
check('Rust block enum', str_contains($rust, '#[serde(rename = "dvtGallery")]') && str_contains($rust, 'DvtGallery(DvtGalleryBlock),'));
check('Rust asset loader', str_contains($rust, 'pub async fn dvt_image_assets(&self)'));
check('Go model and table', str_contains($go, 'type DvtNewsDvtArticle struct {') && str_contains($go, 'func (DvtNewsDvtArticle) TableName() string { return "'.$result['contract']->tableName($result['contract']->typeFor('dvtNews', 'dvtArticle')).'" }'));
check('generated code carries the hash', str_contains($rust, $result['contract']->hash()) && str_contains($go, $result['contract']->hash()));

echo "JSON\n";
$settings->publishTo = 'both';
$publisher->publish('harness: json', false);
$dir = app(JsonWriter::class)->directory();
check('contract.json written', is_file("{$dir}/contract.json"));
$json = json_decode((string) @file_get_contents("{$dir}/dovetail_dvt_news_dvt_article.json"), true);
$mineRows = array_values(array_filter($json ?? [], fn ($r) => $r['element_id'] === $entry->id));
check('type file holds the entry', count($mineRows) === 1 && $mineRows[0]['dvt_money'] === ['amount' => '1999', 'currency' => 'USD'], count($mineRows));
check('dates in JSON are ISO 8601', ($mineRows[0]['dvt_date'] ?? null) === '2026-07-04T19:30:00+00:00', $mineRows[0]['dvt_date'] ?? null);
$settings->publishTo = 'tables';

echo "Cleanup\n";
foreach (array_reverse($created) as $id) {
    if ($el = Elements::getElementById($id, null, '*')) {
        Elements::deleteElement($el, true);
    }
}
$sync->flush();
check('deleted entries leave no rows', row($table, (int) $entry->id) === null && row($briefTable, (int) $brief->id) === null);
cleanup();
$publisher->publish('harness: cleanup', false);
check('the fixture’s tables are dropped on the next publish', ! Schema::hasTable($table) && ! Schema::hasTable($briefTable));
@unlink("{$dir}/dovetail_dvt_news_dvt_article.json");
@unlink("{$dir}/dovetail_dvt_news_dvt_brief.json");

// What a real request does on its way out: persist project config, run terminating callbacks.
$app->terminate();

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
