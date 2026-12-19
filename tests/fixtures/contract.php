<?php

/**
 * A contract that uses every kind and every naming trap Dovetail knows about. The unit tests
 * check generators against it, and tests/compile/run.sh compiles what they generate against the
 * real laravel-rust crate and go.laravel.com module.
 */

use justinholtweb\dovetail\contract\Contract;
use justinholtweb\dovetail\contract\FieldDef;
use justinholtweb\dovetail\contract\Kind;
use justinholtweb\dovetail\contract\TypeDef;

$fields = static function(array $defs): array {
    $out = [];
    foreach ($defs as $def) {
        $out[$def->handle] = $def;
    }
    return $out;
};

$types = [];

$types['assets'] = new TypeDef(
    key: Contract::ASSET_KEY,
    role: TypeDef::ROLE_ASSET,
    name: 'Asset',
    table: 'dovetail_assets',
    label: 'Assets',
);

$types['blog.article'] = new TypeDef(
    key: 'blog.article',
    role: TypeDef::ROLE_ENTRY,
    name: 'BlogArticle',
    table: 'dovetail_blog_article',
    label: 'Article',
    section: 'blog',
    sectionType: 'channel',
    entryType: 'article',
    fields: $fields([
        new FieldDef('summary', 'summary', Kind::TEXT, 'Summary', 'craft\fields\PlainText', instructions: 'Shown on cards. Keep it under */ 200 characters.'),
        new FieldDef('body', 'body', Kind::BLOCKS, 'Body', 'craft\fields\Matrix', blocks: ['block:text', 'block:gallery'], blockEnum: 'BlogArticleBody'),
        new FieldDef('featuredImage', 'featured_image', Kind::RELATION, 'Featured image', 'craft\fields\Assets', target: Kind::TARGET_ASSETS),
        new FieldDef('related', 'related', Kind::RELATION, 'Related', 'craft\fields\Entries', target: Kind::TARGET_ENTRIES),
        new FieldDef('readingTime', 'reading_time', Kind::INTEGER, 'Reading time', 'craft\fields\Number'),
        new FieldDef('rating', 'rating', Kind::FLOAT, 'Rating', 'craft\fields\Number'),
        new FieldDef('featured', 'featured', Kind::BOOLEAN, 'Featured', 'craft\fields\Lightswitch'),
        new FieldDef('eventDate', 'event_date', Kind::DATE, 'Event date', 'craft\fields\Date'),
        new FieldDef('category', 'category', Kind::OPTION, 'Category', 'craft\fields\Dropdown'),
        new FieldDef('tags', 'tags', Kind::OPTIONS, 'Tags', 'craft\fields\Checkboxes'),
        new FieldDef('accent', 'accent', Kind::COLOR, 'Accent', 'craft\fields\Color'),
        new FieldDef('specs', 'specs', Kind::TABLE, 'Specs', 'craft\fields\Table'),
        new FieldDef('cta', 'cta', Kind::LINK, 'Call to action', 'craft\fields\Link'),
        new FieldDef('price', 'price', Kind::MONEY, 'Price', 'craft\fields\Money'),
        new FieldDef('location', 'location', Kind::JSON, 'Location', 'craft\fields\Addresses'),
        new FieldDef('richBody', 'rich_body', Kind::RICH_TEXT, 'Rich body', 'craft\ckeditor\Field'),
        // Traps: a Rust keyword, a name #[model] generates, a base column, Go's embedded type.
        new FieldDef('type', 'type', Kind::TEXT, 'Type'),
        new FieldDef('update', 'update', Kind::TEXT, 'Update'),
        new FieldDef('slug', 'field_slug', Kind::TEXT, 'Slug override'),
        new FieldDef('model', 'model', Kind::TEXT, 'Model'),
        new FieldDef('3dView', 'f_3d_view', Kind::TEXT, '3D view'),
    ]),
);

$types['pages.page'] = new TypeDef(
    key: 'pages.page',
    role: TypeDef::ROLE_ENTRY,
    name: 'Pages',
    table: 'dovetail_pages',
    label: 'Page',
    section: 'pages',
    sectionType: 'structure',
    entryType: 'page',
    hasTitle: true,
    fields: $fields([
        new FieldDef('heroImage', 'hero_image', Kind::RELATION, 'Hero', 'craft\fields\Assets', target: Kind::TARGET_ASSETS),
    ]),
);

$types['block:text'] = new TypeDef(
    key: 'block:text',
    role: TypeDef::ROLE_BLOCK,
    name: 'TextBlock',
    table: null,
    label: 'Text',
    entryType: 'text',
    fields: $fields([
        new FieldDef('copy', 'copy', Kind::RICH_TEXT, 'Copy'),
        new FieldDef('type', 'fieldType', Kind::OPTION, 'Style'),
        new FieldDef('publishedOn', 'publishedOn', Kind::DATE, 'Published on'),
        new FieldDef('link', 'link', Kind::LINK, 'Link'),
        new FieldDef('cost', 'cost', Kind::MONEY, 'Cost'),
        new FieldDef('extra', 'extra', Kind::JSON, 'Extra'),
        new FieldDef('flag', 'flag', Kind::BOOLEAN, 'Flag'),
        new FieldDef('labels', 'labels', Kind::OPTIONS, 'Labels'),
        new FieldDef('rows', 'rows', Kind::TABLE, 'Rows'),
    ]),
);

$types['block:gallery'] = new TypeDef(
    key: 'block:gallery',
    role: TypeDef::ROLE_BLOCK,
    name: 'GalleryBlock',
    table: null,
    label: 'Gallery',
    entryType: 'gallery',
    fields: $fields([
        new FieldDef('images', 'images', Kind::RELATION, 'Images', target: Kind::TARGET_ASSETS),
        new FieldDef('captions', 'captions', Kind::BLOCKS, 'Captions', blocks: ['block:text'], blockEnum: 'GalleryBlockCaptions'),
        new FieldDef('count', 'count', Kind::INTEGER, 'Count'),
        new FieldDef('ratio', 'ratio', Kind::FLOAT, 'Ratio'),
    ]),
);

return new Contract($types, 'craft_', '5.9.0', '2026-12-19T12:00:00+00:00');
