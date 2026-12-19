<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Tests;

use CraftCms\Cms\Plugin\Testing\PluginTestCase;
use JustinHoltWeb\Dovetail\Tests\Support\CreatesContent;

abstract class TestCase extends PluginTestCase
{
    use CreatesContent;
}
