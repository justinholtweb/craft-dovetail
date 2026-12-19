<?php

namespace justinholtweb\dovetail\queue;

use Craft;
use craft\queue\BaseJob;
use justinholtweb\dovetail\Plugin;

/**
 * Rewrites the JSON files of types that lost a row.
 */
class WriteJsonJob extends BaseJob
{
    /** @var list<string> */
    public array $typeKeys = [];

    public function execute($queue): void
    {
        Plugin::getInstance()->sync->writeJson($this->typeKeys);
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('dovetail', 'Rewriting Dovetail JSON');
    }
}
