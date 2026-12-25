<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('website_traffic_stats', 'visit_minute')) {
            return;
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(file_get_contents(database_path('sql/2026_12_13_add_visit_minute_to_website_traffic_stats.sql')));

            return;
        }

        Schema::table('website_traffic_stats', function (Blueprint $table): void {
            $table->unsignedTinyInteger('visit_minute')->default(60);
            $table->dropUnique('website_traffic_stats_bucket_unique');
            $table->unique(['visit_date', 'visit_hour', 'visit_minute', 'page_name', 'device_category'], 'website_traffic_stats_minute_unique');
        });
    }

    public function down(): void
    {
        // Keep the timing data. Older collectors can still write to the default hourly bucket.
    }
};
