<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Tests\Support;

use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Lightswitch;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Money;
use CraftCms\Cms\Field\Number;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\LayoutElements\Entries\EntryTitleField;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Data\SectionSiteSettings;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;
use JustinHoltWeb\Dovetail\Plugin;

/**
 * A `news` channel whose `story` entry type has text, number, lightswitch, money and a Matrix
 * field of `quote` blocks, saved through Craft's own services. Syncs run in-process.
 */
trait CreatesContent
{
    protected ?Section $section = null;

    protected ?EntryType $entryType = null;

    protected function section(): Section
    {
        if ($this->section !== null) {
            return $this->section;
        }

        Plugin::settings()->useQueue = false;

        $quoteText = $this->saveField(new PlainText(['name' => 'Quote', 'handle' => 'quoteText']));
        $quote = $this->saveEntryType('quote', 'Quote', [$quoteText], false);

        $this->entryType = $this->saveEntryType('story', 'Story', [
            $this->saveField(new PlainText(['name' => 'Summary', 'handle' => 'summary'])),
            $this->saveField(new Number(['name' => 'Reading time', 'handle' => 'readingTime', 'decimals' => 0])),
            $this->saveField(new Lightswitch(['name' => 'Featured', 'handle' => 'featured'])),
            $this->saveField(new Money(['name' => 'Price', 'handle' => 'price', 'currency' => 'USD'])),
            $this->saveField(new Matrix(['name' => 'Body', 'handle' => 'body', 'entryTypes' => [$quote->uid]])),
        ], true);

        $section = new Section([
            'name' => 'News',
            'handle' => 'news',
            'type' => SectionType::Channel,
            'siteSettings' => [
                new SectionSiteSettings([
                    'siteId' => Sites::getPrimarySite()->id,
                    'enabledByDefault' => true,
                    'hasUrls' => true,
                    'uriFormat' => 'news/{slug}',
                    'template' => 'news/_entry',
                ]),
            ],
        ]);
        $section->setEntryTypes([$this->entryType]);
        expect(Sections::saveSection($section))->toBeTrue();

        return $this->section = $section;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    protected function createStory(string $title = 'Harbour reopens', array $fields = [], array $attributes = []): Entry
    {
        $section = $this->section();

        $entry = new Entry([
            'sectionId' => $section->id,
            'typeId' => $this->entryType->id,
            'siteId' => Sites::getPrimarySite()->id,
            'title' => $title,
            'enabled' => true,
            ...$attributes,
        ]);
        $entry->setAuthorIds([$this->admin()->id]);
        $entry->setFieldValues($fields);

        expect(Elements::saveElement($entry))->toBeTrue(json_encode($entry->errors()->getMessages()) ?: '');

        return $entry;
    }

    protected function admin(): User
    {
        return User::find()->admin()->one() ?? throw new \RuntimeException('No admin user.');
    }

    private function saveField(FieldInterface $field): FieldInterface
    {
        expect(Fields::saveField($field))->toBeTrue(json_encode($field->errors()->getMessages()) ?: '');

        return $field;
    }

    /**
     * @param  list<FieldInterface>  $fields
     */
    private function saveEntryType(string $handle, string $name, array $fields, bool $title): EntryType
    {
        $layout = new FieldLayout(['type' => Entry::class]);
        $elements = $title ? [new EntryTitleField] : [];
        foreach ($fields as $field) {
            $elements[] = new CustomField($field);
        }
        $layout->setTabs([['name' => 'Content', 'elements' => $elements]]);

        $entryType = new EntryType(['name' => $name, 'handle' => $handle, 'hasTitleField' => $title]);
        $entryType->setFieldLayout($layout);
        expect(EntryTypes::saveEntryType($entryType))->toBeTrue(json_encode($entryType->errors()->getMessages()) ?: '');

        return $entryType;
    }
}
