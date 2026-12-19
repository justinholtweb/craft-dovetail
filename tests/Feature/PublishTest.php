<?php

declare(strict_types=1);

use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JustinHoltWeb\Dovetail\Contract\Change;
use JustinHoltWeb\Dovetail\Contract\Kind;
use JustinHoltWeb\Dovetail\Plugin;
use JustinHoltWeb\Dovetail\Services\Contracts;
use JustinHoltWeb\Dovetail\Services\Publisher;
use JustinHoltWeb\Dovetail\Services\Sync;
use JustinHoltWeb\Dovetail\Services\TableWriter;

use function CraftCms\Cms\cp_url;

function storyRow(int $elementId): ?array
{
    $row = DB::table('dovetail_news_story')->where('element_id', $elementId)->first();

    return $row === null ? null : (array) $row;
}

it('installs its own tables', function () {
    expect(Schema::hasTable('dovetail_contracts'))->toBeTrue()
        ->and(Schema::hasTable('dovetail_meta'))->toBeTrue();
});

it('builds a contract from the content model', function () {
    $this->section();
    $type = app(Contracts::class)->draft(true)->typeFor('news', 'story');

    expect($type)->not->toBeNull()
        ->and($type->name)->toBe('NewsStory')
        ->and($type->table)->toBe('dovetail_news_story')
        ->and(array_map(fn ($f) => $f->kind, $type->fields))->toBe([
            'summary' => Kind::TEXT,
            'readingTime' => Kind::INTEGER,
            'featured' => Kind::BOOLEAN,
            'price' => Kind::MONEY,
            'body' => Kind::BLOCKS,
        ])
        ->and($type->field('body')->blocks)->toBe(['block:quote'])
        ->and($type->sectionType)->toBe('channel');
});

it('publishes, fills tables and records history', function () {
    $story = $this->createStory('First', ['summary' => 'Hello', 'readingTime' => 4, 'featured' => true]);

    $result = app(Publisher::class)->publish('test', false);

    expect($result['rebuilt'])->toContain('news.story')
        ->and($result['backfilled']['news.story'])->toBe(1)
        ->and(Schema::hasTable('dovetail_news_story'))->toBeTrue()
        ->and(app(TableWriter::class)->readMeta()['contract_hash'])->toBe($result['contract']->hash())
        ->and(app(Contracts::class)->history())->toHaveCount(1);

    $row = storyRow($story->id);
    expect($row['title'])->toBe('First')
        ->and($row['summary'])->toBe('Hello')
        ->and((int) $row['reading_time'])->toBe(4)
        ->and((int) $row['featured'])->toBe(1)
        ->and(json_decode($row['author_ids'], true))->toBe([$this->admin()->id])
        ->and(json_decode($row['body'], true))->toBe([]);

    expect(app(Contracts::class)->pendingChanges(true))->toBe([]);
});

it('keeps rows in step with saves and deletes', function () {
    $this->section();
    app(Publisher::class)->publish(null, false);

    $story = $this->createStory('Second', [
        'price' => ['value' => '12.50', 'currency' => 'USD'],
        'body' => [
            'entries' => ['new1' => ['type' => 'quote', 'fields' => ['quoteText' => 'Ahoy']]],
            'sortOrder' => ['new1'],
        ],
    ]);
    app(Sync::class)->flush();

    $row = storyRow($story->id);
    $body = json_decode($row['body'], true);
    expect($row)->not->toBeNull()
        ->and(json_decode($row['price'], true))->toBe(['amount' => '1250', 'currency' => 'USD'])
        ->and($body)->toHaveCount(1)
        ->and($body[0]['type'])->toBe('quote')
        ->and($body[0]['quoteText'])->toBe('Ahoy');

    $story->enabled = false;
    Elements::saveElement($story);
    app(Sync::class)->flush();
    expect(storyRow($story->id))->toBeNull();

    $story->enabled = true;
    Elements::saveElement($story);
    app(Sync::class)->flush();
    expect(storyRow($story->id))->not->toBeNull();

    Elements::deleteElement($story);
    expect(storyRow($story->id))->toBeNull();
});

it('grades a model change and rebuilds only what changed', function () {
    $this->section();
    app(Publisher::class)->publish(null, false);

    $this->entryType->name = 'Story renamed';
    $layout = $this->entryType->getFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements(array_values(array_filter(
        $tab->getElements(),
        fn ($el) => ! ($el instanceof CustomField && $el->getField()->handle === 'featured'),
    )));
    $this->entryType->setFieldLayout($layout);
    expect(EntryTypes::saveEntryType($this->entryType))->toBeTrue();

    $changes = app(Contracts::class)->pendingChanges(true);
    $breaking = array_values(array_filter($changes, fn (Change $c) => $c->severity === Change::BREAKING));
    expect($breaking)->toHaveCount(1)
        ->and($breaking[0]->field)->toBe('featured')
        ->and($breaking[0]->rebuildsTable)->toBeTrue();

    $result = app(Publisher::class)->publish(null, false);
    expect($result['rebuilt'])->toBe(['news.story'])
        ->and(Schema::hasColumn('dovetail_news_story', 'featured'))->toBeFalse();
});

it('runs its console commands', function () {
    $this->section();

    $this->artisan('dovetail:contract')->assertSuccessful();
    $this->artisan('dovetail:contract --fail-on-changes')->assertFailed();
    $this->artisan('dovetail:contract:publish --now --yes')->assertSuccessful();
    $this->artisan('dovetail:contract --fail-on-changes')->assertSuccessful();
    $this->artisan('dovetail:generate rust')->expectsOutputToContain('pub struct NewsStory {')->assertSuccessful();
    $this->artisan('dovetail:generate go')->expectsOutputToContain('type NewsStory struct {')->assertSuccessful();
    $this->artisan('dovetail:generate cobol')->assertExitCode(2);
    $this->artisan('dovetail:sync')->assertSuccessful();
    $this->artisan('craft:dovetail/contract')->assertSuccessful();
});

it('renders its CP screens', function () {
    $this->section();
    app(Publisher::class)->publish(null, false);
    $admin = $this->admin();

    $this->actingAs($admin)->get(cp_url('dovetail'))->assertOk()->assertSee('dovetail-contract', false)->assertSee('NewsStory', false);
    $this->actingAs($admin)->get(cp_url('dovetail/code'))->assertOk()->assertSee('dovetail-source', false)->assertSee('#[model(table', false);
    $this->actingAs($admin)->get(cp_url('dovetail/code/go'))->assertOk();
    $this->actingAs($admin)->get(cp_url('dovetail/history'))->assertOk()->assertSee('dovetail-history', false);
    $this->actingAs($admin)->get(cp_url('dovetail/code/rust/download'))->assertOk()->assertSee('pub struct NewsStory {', false);
    $this->actingAs($admin)->get(cp_url('dovetail/contract.json'))->assertOk()->assertJsonPath('dovetail', 1);
    $this->actingAs($admin)->get(cp_url('dovetail/code/cobol'))->assertNotFound();
    $this->actingAs($admin)->get(cp_url('settings/plugins/dovetail'))->assertOk();

    expect(Plugin::getInstance()->getCpNavItem())->not->toBeNull();
});

it('syncs and backfills through queue jobs', function () {
    $this->section();
    $settings = Plugin::settings();
    $settings->useQueue = true;

    $first = $this->createStory('Before publish', ['summary' => 'one']);
    $result = app(Publisher::class)->publish(null, true);
    expect($result['queued'])->toBeTrue()
        // The test queue connection is `sync`, so BackfillJob has already run.
        ->and(storyRow($first->id)['summary'])->toBe('one');

    $second = $this->createStory('After publish', ['summary' => 'two']);
    expect(app(Sync::class)->hasPending())->toBeTrue();
    app(Sync::class)->flush();
    expect(storyRow($second->id)['summary'])->toBe('two')
        ->and(app(Sync::class)->hasPending())->toBeFalse();
});

it('publishes JSON files alongside tables', function () {
    $dir = storage_path('framework/testing/dovetail-'.bin2hex(random_bytes(3)));
    $settings = Plugin::settings();
    $settings->publishTo = 'both';
    $settings->jsonPath = $dir;

    $story = $this->createStory('Filed', ['price' => ['value' => '3', 'currency' => 'USD']]);
    app(Publisher::class)->publish(null, false);

    $rows = json_decode((string) file_get_contents("{$dir}/dovetail_news_story.json"), true);
    expect(is_file("{$dir}/contract.json"))->toBeTrue()
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]['element_id'])->toBe($story->id)
        ->and($rows[0]['price'])->toBe(['amount' => '300', 'currency' => 'USD'])
        ->and(storyRow($story->id))->not->toBeNull();

    \Illuminate\Support\Facades\File::deleteDirectory($dir);
});
