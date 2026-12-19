<?php

/**
 * Integration checks for Dovetail on a real Craft 5 install.
 *
 * Needs the content model in fixture.yaml (run.sh applies it with Archie, then removes it).
 * Run inside the site: `php /path/to/craft-dovetail/tests/integration/check.php`.
 *
 * Every entry this creates is hard-deleted at the end; the plugin's settings are only changed in
 * memory.
 */

use craft\elements\Asset;
use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use justinholtweb\dovetail\contract\Change;
use justinholtweb\dovetail\contract\Kind;
use justinholtweb\dovetail\Plugin;
use Money\Currency;
use Money\Money;

$root = getenv('CRAFT_ROOT') ?: '/var/www/html';
require $root . '/bootstrap.php';
/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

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
        echo "  FAIL  {$label}" . ($detail !== null ? ' — ' . json_encode($detail, JSON_UNESCAPED_SLASHES) : '') . "\n";
    }
}

function row(string $table, int $elementId, string $site = 'default'): ?array
{
    $row = (new craft\db\Query())->from($table)->where(['element_id' => $elementId, 'site' => $site])->one();
    if ($row === null) {
        return null;
    }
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

$plugin = Plugin::getInstance();
$settings = $plugin->getSettings();
$settings->useQueue = false;
$settings->publishTo = 'tables';
$created = [];

$sites = Craft::$app->getSites();
$default = $sites->getSiteByHandle('default');
$other = $sites->getSiteByHandle('additionalSite');

echo "Contract\n";
$draft = $plugin->contracts->draft(true);
$article = $draft->typeFor('dvtNews', 'dvtArticle');
check('the fixture’s article type is in the draft', $article !== null);
$expected = [
    'dvtText' => Kind::TEXT, 'dvtInt' => Kind::INTEGER, 'dvtFloat' => Kind::FLOAT, 'dvtSwitch' => Kind::BOOLEAN,
    'dvtDate' => Kind::DATE, 'dvtDropdown' => Kind::OPTION, 'dvtChecks' => Kind::OPTIONS, 'dvtColor' => Kind::COLOR,
    'dvtTable' => Kind::TABLE, 'dvtLink' => Kind::LINK, 'dvtMoney' => Kind::MONEY, 'dvtImage' => Kind::RELATION,
    'dvtRelated' => Kind::RELATION, 'dvtRich' => Kind::RICH_TEXT, 'dvtBody' => Kind::BLOCKS,
];
$kinds = array_map(fn($f) => $f->kind, $article?->fields ?? []);
check('every field has the kind it should', $kinds === $expected, array_diff_assoc($expected, $kinds));
check('names, table and columns', $article?->name === 'DvtNewsDvtArticle' && $article->table === 'dovetail_dvt_news_dvt_article' && $article->field('dvtFloat')?->column === 'dvt_float', [$article?->name, $article?->table]);
check('relation targets', $article?->field('dvtImage')?->target === Kind::TARGET_ASSETS && $article->field('dvtRelated')?->target === Kind::TARGET_ENTRIES);
$body = $article?->field('dvtBody');
check('the Matrix field lists both block types', $body?->blocks === ['block:dvtTextBlock', 'block:dvtGallery'] && $body->blockEnum === 'DvtNewsDvtArticleDvtBody', $body?->toArray());
$gallery = $draft->type('block:dvtGallery');
check('nested Matrix inside a block type', $gallery?->field('dvtInner')?->kind === Kind::BLOCKS && $gallery->field('dvtInner')->blocks === ['block:dvtNote']);
check('block fields keep their handles as JSON keys', $draft->type('block:dvtTextBlock')?->field('dvtRich')?->column === 'dvtRich');

$pending = $plugin->contracts->pendingChanges();
$mine = array_values(array_filter($pending, fn(Change $c) => str_starts_with($c->type, 'dvtNews.') || str_starts_with($c->type, 'block:dvt')));
check('pending changes list the new types as additive', $mine !== [] && !array_filter($mine, fn(Change $c) => $c->severity === Change::BREAKING), array_map(fn($c) => $c->message, $mine));

echo "Publish\n";
$result = $plugin->publisher->publish('integration: fixture', false);
$contract = $result['contract'];
$table = $contract->tableName($contract->typeFor('dvtNews', 'dvtArticle'));
$briefTable = $contract->tableName($contract->typeFor('dvtNews', 'dvtBrief'));
check('article table created', Craft::$app->getDb()->tableExists($table));
check('nothing left pending', $plugin->contracts->pendingChanges() === [], array_map(fn($c) => $c->message, $plugin->contracts->pendingChanges()));
check('meta holds the contract hash', $plugin->tables->readMeta()['contract_hash'] === $contract->hash());

$columns = array_keys(Craft::$app->getDb()->getTableSchema($table, true)->columns);
check('columns follow the contract', array_slice($columns, 18) === array_map(fn($f) => $f->column, array_values($article->fields)), array_slice($columns, 18));

echo "Entries\n";
$asset = Asset::find()->kind('image')->one();
$section = Craft::$app->getEntries()->getSectionByHandle('dvtNews');
// The section belongs to the fixture alone: clear anything an aborted run left in it.
foreach (Entry::find()->sectionId($section->id)->site('*')->unique()->status(null)->all() as $leftover) {
    Craft::$app->getElements()->deleteElement($leftover, true);
}
$plugin->sync->flush();
$types = [];
foreach ($section->getEntryTypes() as $t) {
    $types[$t->handle] = $t;
}

$brief = new Entry(['sectionId' => $section->id, 'typeId' => $types['dvtBrief']->id, 'siteId' => $default->id, 'title' => 'Dovetail brief', 'authorId' => 1]);
$brief->setFieldValue('dvtText', 'brief text');
Craft::$app->getElements()->saveElement($brief);
$created[] = $brief->id;

$entry = new Entry(['sectionId' => $section->id, 'typeId' => $types['dvtArticle']->id, 'siteId' => $default->id, 'title' => 'Dovetail article', 'slug' => 'dovetail-article-' . StringHelper::randomString(6), 'authorId' => 1]);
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
                'dvtInner' => [
                    'sortOrder' => ['new1'],
                    'entries' => ['new1' => ['type' => 'dvtNote', 'fields' => ['dvtCaption' => 'inner caption']]],
                ],
            ]],
        ],
        // Craft only keeps new nested entries that sortOrder lists.
        'sortOrder' => ['new1', 'new2'],
    ],
]);
$saved = Craft::$app->getElements()->saveElement($entry);
check('article saves', $saved, $entry->getErrors());
$created[] = $entry->id;
$plugin->sync->flush();

$row = row($table, $entry->id);
check('row written on save', $row !== null);
check('title, slug, status', $row['title'] === 'Dovetail article' && $row['status'] === 'live' && str_starts_with((string)$row['slug'], 'dovetail-article-'), [$row['title'] ?? null, $row['status'] ?? null]);
check('uri and url', $row['uri'] === 'dvt-news/' . $row['slug'] && str_ends_with((string)$row['url'], '/dvt-news/' . $row['slug']), [$row['uri'], $row['url']]);
check('author ids', $row['author_ids'] === [1], $row['author_ids']);
check('text', $row['dvt_text'] === 'Hello “Rust”');
check('integer', (int)$row['dvt_int'] === 42 && preg_match('/^\d+$/', (string)$row['dvt_int']));
check('float', abs((float)$row['dvt_float'] - 3.25) < 0.0001);
check('boolean', (int)$row['dvt_switch'] === 1);
check('date stored as UTC', $row['dvt_date'] === '2026-07-04 19:30:00', $row['dvt_date']);
check('dropdown', $row['dvt_dropdown'] === 'blue');
check('checkboxes', $row['dvt_checks'] === ['one', 'three'], $row['dvt_checks']);
check('color', strtolower((string)$row['dvt_color']) === '#d77d2b', $row['dvt_color']);
check('table rows by column handle', $row['dvt_table'] === [['key' => 'width', 'value' => 300], ['key' => 'height', 'value' => 250]] || $row['dvt_table'] === [['key' => 'width', 'value' => '300'], ['key' => 'height', 'value' => '250']], $row['dvt_table']);
check('link', ($row['dvt_link']['type'] ?? null) === 'url' && ($row['dvt_link']['url'] ?? null) === 'https://laravel.com/rust', $row['dvt_link']);
check('money in minor units', $row['dvt_money'] === ['amount' => '1999', 'currency' => 'USD'], $row['dvt_money']);
check('asset relation', $asset === null || $row['dvt_image'] === [$asset->id], $row['dvt_image']);
check('entry relation', $row['dvt_related'] === [$brief->id], $row['dvt_related']);
check('rich text', $row['dvt_rich'] === '<p>Rich <strong>text</strong></p>', $row['dvt_rich']);

$blocks = $row['dvt_body'];
check('two blocks in order', is_array($blocks) && count($blocks) === 2 && $blocks[0]['type'] === 'dvtTextBlock' && $blocks[1]['type'] === 'dvtGallery', $blocks);
check('block fields keyed by handle', ($blocks[0]['dvtRich'] ?? null) === '<p>Block one</p>' && ($blocks[0]['dvtSwitch'] ?? null) === true, $blocks[0] ?? null);
check('nested Matrix inside a block', ($blocks[1]['dvtInner'][0]['type'] ?? null) === 'dvtNote' && ($blocks[1]['dvtInner'][0]['dvtCaption'] ?? null) === 'inner caption', $blocks[1] ?? null);
check('block ids are the nested entries’ ids', is_int($blocks[0]['id'] ?? null) && $blocks[0]['id'] > 0);

$second = row($table, $entry->id, 'additionalSite');
check('a row per site', $second !== null && (int)$second['site_id'] === $other->id, $second['site'] ?? null);

echo "Sync\n";
// Edit a nested entry on its own: the owner's row must follow.
$nested = Entry::find()->ownerId($entry->id)->fieldId(Craft::$app->getFields()->getFieldByHandle('dvtBody')->id)->siteId($default->id)->type('dvtTextBlock')->one();
$nested->setFieldValue('dvtRich', '<p>Edited block</p>');
Craft::$app->getElements()->saveElement($nested);
$plugin->sync->flush();
$row = row($table, $entry->id);
check('saving a nested entry resyncs its owner', ($row['dvt_body'][0]['dvtRich'] ?? null) === '<p>Edited block</p>', $row['dvt_body'][0] ?? null);

$entry = Entry::find()->id($entry->id)->siteId($other->id)->one();
$entry->enabledForSite = false;
Craft::$app->getElements()->saveElement($entry);
$plugin->sync->flush();
check('disabled in one site: that row goes', row($table, $entry->id, 'additionalSite') === null);
check('…and the other site’s stays', row($table, $entry->id) !== null);

$future = new Entry(['sectionId' => $section->id, 'typeId' => $types['dvtBrief']->id, 'siteId' => $default->id, 'title' => 'Scheduled', 'postDate' => new DateTime('+10 days'), 'authorId' => 1]);
Craft::$app->getElements()->saveElement($future);
$created[] = $future->id;
$plugin->sync->flush();
check('future entries are published as pending', (row($briefTable, $future->id)['status'] ?? null) === 'pending');

$disabled = new Entry(['sectionId' => $section->id, 'typeId' => $types['dvtBrief']->id, 'siteId' => $default->id, 'title' => 'Off', 'enabled' => false, 'authorId' => 1]);
Craft::$app->getElements()->saveElement($disabled);
$created[] = $disabled->id;
$plugin->sync->flush();
check('disabled entries are not published', row($briefTable, $disabled->id) === null);

$draftEntry = Craft::$app->getDrafts()->createDraft(Entry::find()->id($brief->id)->one(), 1);
$draftEntry->title = 'Draft title';
Craft::$app->getElements()->saveElement($draftEntry);
$plugin->sync->flush();
check('drafts never reach the table', (row($briefTable, $brief->id)['title'] ?? null) === 'Dovetail brief');
Craft::$app->getElements()->deleteElement($draftEntry, true);

Craft::$app->getElements()->deleteElement($future);
check('deleting removes rows straight away', row($briefTable, $future->id) === null);

echo "Model changes\n";
// Add a field to the brief layout and take dvtText out of it.
$fieldsService = Craft::$app->getFields();
$extra = new PlainText(['name' => 'Dovetail extra', 'handle' => 'dvtExtra']);
check('test field saves', $fieldsService->saveField($extra), $extra->getErrors());
$briefType = Craft::$app->getEntries()->getEntryTypeByHandle('dvtBrief');
$layout = $briefType->getFieldLayout();
$tab = $layout->getTabs()[0];
$elements = array_values(array_filter($tab->getElements(), fn($el) => !($el instanceof CustomField && $el->getField()->handle === 'dvtText')));
$elements[] = new CustomField($extra);
$tab->setElements($elements);
$briefType->setFieldLayout($layout);
Craft::$app->getEntries()->saveEntryType($briefType);

$pending = $plugin->contracts->pendingChanges(true);
$byField = [];
foreach ($pending as $c) {
    if ($c->type === 'dvtNews.dvtBrief') {
        $byField[$c->field] = $c->severity;
    }
}
check('a new field is additive', ($byField['dvtExtra'] ?? null) === Change::ADDITIVE, $byField);
check('a removed field is breaking', ($byField['dvtText'] ?? null) === Change::BREAKING, $byField);
check('the live table is untouched until publish', in_array('dvt_text', array_keys(Craft::$app->getDb()->getTableSchema($briefTable, true)->columns), true));

// (Saving an entry in the same process that just changed its entry type's layout trips Craft's
// changed-fields bookkeeping, so the refill is checked without a save.)
$result = $plugin->publisher->publish('integration: brief change', false);
$columns = array_keys(Craft::$app->getDb()->getTableSchema($briefTable, true)->columns);
check('republish rebuilds the changed table', in_array('dovetail_dvt_news_dvt_brief', array_map(fn($k) => $result['contract']->types[$k]->table, $result['rebuilt']), true) && in_array('dvt_extra', $columns, true) && !in_array('dvt_text', $columns, true), $columns);
$refilled = row($briefTable, $brief->id);
check('…refills it with the new column', $refilled !== null && array_key_exists('dvt_extra', $refilled) && $refilled['title'] === 'Dovetail brief', $refilled);
check('…and leaves unchanged tables alone', !in_array('dvtNews.dvtArticle', $result['rebuilt'], true));

echo "Generated code\n";
$rust = $plugin->generators->get('rust')->generate($result['contract']);
$go = $plugin->generators->get('go')->generate($result['contract']);
check('Rust model for the article', str_contains($rust, 'pub struct DvtNewsDvtArticle {') && str_contains($rust, 'pub dvt_body: Json<Vec<DvtNewsDvtArticleDvtBody>>,'));
check('Rust block enum', str_contains($rust, '#[serde(rename = "dvtGallery")]') && str_contains($rust, 'DvtGallery(DvtGalleryBlock),'));
check('Rust asset loader', str_contains($rust, 'pub async fn dvt_image_assets(&self)'));
check('Go model and table', str_contains($go, 'type DvtNewsDvtArticle struct {') && str_contains($go, 'func (DvtNewsDvtArticle) TableName() string { return "' . $table . '" }'));
check('generated code carries the hash', str_contains($rust, $result['contract']->hash()) && str_contains($go, $result['contract']->hash()));

echo "JSON\n";
$settings->publishTo = 'both';
$plugin->publisher->publish('integration: json', false);
$dir = $plugin->json->directory();
check('contract.json written', is_file("{$dir}/contract.json"));
$json = json_decode((string)@file_get_contents("{$dir}/dovetail_dvt_news_dvt_article.json"), true);
$mine = array_values(array_filter($json ?? [], fn($r) => $r['element_id'] === $entry->id));
check('type file holds the entry', count($mine) === 1 && $mine[0]['dvt_money'] === ['amount' => '1999', 'currency' => 'USD'], count($mine));
check('dates in JSON are ISO 8601', ($mine[0]['dvt_date'] ?? null) === '2026-07-04T19:30:00+00:00', $mine[0]['dvt_date'] ?? null);

echo "Cleanup\n";
foreach (array_reverse($created) as $id) {
    $el = Craft::$app->getElements()->getElementById($id, null, '*');
    if ($el) {
        Craft::$app->getElements()->deleteElement($el, true);
    }
}
$plugin->sync->flush();
check('deleted entries leave no rows', row($table, $entry->id) === null && row($briefTable, $brief->id) === null);
$fieldsService->deleteField($fieldsService->getFieldByHandle('dvtExtra'));

// What a real request does on its way out: persist project config and flush Dovetail's syncs.
$app->trigger(yii\base\Application::EVENT_AFTER_REQUEST);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
