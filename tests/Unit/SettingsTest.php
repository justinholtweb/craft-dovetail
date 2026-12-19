<?php

declare(strict_types=1);

use JustinHoltWeb\Dovetail\Models\Settings;

it('reads `*`, empty and lists of handles', function () {
    expect(Settings::handleList('*'))->toBeNull()
        ->and(Settings::handleList(null))->toBeNull()
        ->and(Settings::handleList([]))->toBeNull()
        ->and(Settings::handleList(['*']))->toBeNull()
        ->and(Settings::handleList('blog, news'))->toBe(['blog', 'news'])
        ->and(Settings::handleList(['blog', 'blog', '']))->toBe(['blog']);
});

it('validates its settings', function () {
    $settings = new Settings;
    expect($settings->validate())->toBeTrue();

    $settings->publishTo = 'ftp';
    $settings->goPackage = 'Not-Go';
    $settings->defaultLanguage = 'cobol';
    expect($settings->validate())->toBeFalse()
        ->and(array_keys($settings->errors()->getMessages()))->toEqualCanonicalizing(['publishTo', 'goPackage', 'defaultLanguage']);
});

it('says where it publishes', function () {
    $settings = new Settings;
    expect($settings->publishesTables())->toBeTrue()->and($settings->publishesJson())->toBeFalse();

    $settings->publishTo = Settings::PUBLISH_BOTH;
    expect($settings->publishesTables())->toBeTrue()->and($settings->publishesJson())->toBeTrue();
});
