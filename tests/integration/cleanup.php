<?php

/**
 * Removes what check.php adds outside the fixture blueprint (the dvtExtra field). Entries go
 * with the fixture's section when run.sh rolls the blueprint back.
 */

$root = getenv('CRAFT_ROOT') ?: '/var/www/html';
require $root . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$fields = Craft::$app->getFields();
foreach ($fields->getAllFields() as $field) {
    if ($field->handle !== 'dvtExtra') {
        continue;
    }
    if (Craft::$app->getProjectConfig()->get("fields.{$field->uid}") !== null) {
        $fields->deleteField($field);
    } else {
        // Saved by a run that never wrote project config: only the row exists.
        craft\helpers\Db::delete(craft\db\Table::FIELDS, ['id' => $field->id]);
    }
    echo "deleted field dvtExtra ({$field->id})\n";
}

// What a real request does on its way out: write project config changes to storage.
$app->trigger(yii\base\Application::EVENT_AFTER_REQUEST);
