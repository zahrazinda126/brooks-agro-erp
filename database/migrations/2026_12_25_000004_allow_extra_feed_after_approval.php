<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An approved feed record is kept when more feed is recorded later that day, so a house may have an
 * approved record and one waiting to be checked. Two waiting records are still refused.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Added first: MySQL needs an index that starts with the house for its foreign key.
        Schema::table('feed_consumptions', fn (Blueprint $table) => $table->index(['poultry_house_id', 'used_on'], 'feed_house_day_index'));
        Schema::table('feed_consumptions', fn (Blueprint $table) => $table->dropUnique('feed_house_use_unique'));
        if (in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement("create unique index feed_house_unapproved_unique on feed_consumptions (poultry_house_id, used_on, feed_type_id) where status <> 'approved'");
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) DB::statement('drop index feed_house_unapproved_unique');
        // Fails, changing no records, if a house already has two records for one feed and day.
        Schema::table('feed_consumptions', fn (Blueprint $table) => $table->unique(['poultry_house_id', 'used_on', 'feed_type_id'], 'feed_house_use_unique'));
        Schema::table('feed_consumptions', fn (Blueprint $table) => $table->dropIndex('feed_house_day_index'));
    }
};
