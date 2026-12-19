<?php

declare(strict_types=1);

use JustinHoltWeb\Dovetail\Tests\TestCase;

/*
 | Feature and Unit suites run on a real Craft 6 install with Dovetail installed, on in-memory
 | SQLite (CraftCms\Cms\Plugin\Testing\PluginTestCase), so nothing touches a shared database.
 | tests/Core holds the shared core's PHPUnit tests, copied from the Craft 5 line by bin/core-sync;
 | they need no Craft at all.
 */
uses(TestCase::class)->in('Unit', 'Feature');
