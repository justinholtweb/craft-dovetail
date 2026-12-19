<?php

namespace justinholtweb\dovetail\migrations;

use craft\db\Migration;
use craft\db\Table;

/**
 * Dovetail's own tables. The published tables (`dovetail_<section>_<type>`, `dovetail_assets`)
 * are created on publish and dropped on uninstall.
 */
class Install extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->tableExists('{{%dovetail_contracts}}')) {
            $this->createTable('{{%dovetail_contracts}}', [
                'id' => $this->primaryKey(),
                'hash' => $this->char(64)->notNull(),
                'contract' => $this->longText()->notNull(),
                'note' => $this->string(),
                'publishedById' => $this->integer(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, '{{%dovetail_contracts}}', ['hash']);
            $this->addForeignKey(null, '{{%dovetail_contracts}}', ['publishedById'], Table::USERS, ['id'], 'SET NULL');
        }

        // Read by consumers: keep it free of Craft conventions (no dateCreated, no uid).
        if (!$this->db->tableExists('{{%dovetail_meta}}')) {
            $this->createTable('{{%dovetail_meta}}', [
                'name' => $this->string(64)->notNull(),
                'value' => $this->text(),
                'PRIMARY KEY([[name]])',
            ]);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $prefix = $this->db->tablePrefix;
        $schema = $this->db->getSchema();

        foreach ($schema->getTableNames('', true) as $table) {
            if (str_starts_with($table, $prefix . 'dovetail_')) {
                $this->dropTableIfExists($table);
            }
        }

        return true;
    }
}
