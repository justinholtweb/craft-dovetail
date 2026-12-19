<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Database\Migrations;

use CraftCms\Cms\Database\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dovetail's own tables. Sites upgrading from Dovetail 5 already have both, with the same
 * columns, so the contract history and the published tables carry over untouched.
 *
 * The published tables (`dovetail_<section>_<type>`, `dovetail_assets`) are created on publish
 * and dropped on uninstall.
 */
class Install extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('dovetail_contracts')) {
            Schema::create('dovetail_contracts', function (Blueprint $table): void {
                $table->integer('id', true);
                $table->char('hash', 64)->index();
                $table->longText('contract');
                $table->string('note')->nullable();
                $table->integer('publishedById')->nullable();
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->default('0');
            });
        }

        // Read by consumers: keep it free of Craft conventions (no dateCreated, no uid).
        if (! Schema::hasTable('dovetail_meta')) {
            Schema::create('dovetail_meta', function (Blueprint $table): void {
                $table->string('name', 64)->primary();
                $table->text('value')->nullable();
            });
        }
    }

    public function down(): void
    {
        $prefix = (string) DB::connection()->getTablePrefix();

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            $local = $prefix !== '' && str_starts_with($table, $prefix) ? substr($table, strlen($prefix)) : $table;

            if (str_starts_with($local, 'dovetail_')) {
                Schema::dropIfExists($local);
            }
        }
    }
}
