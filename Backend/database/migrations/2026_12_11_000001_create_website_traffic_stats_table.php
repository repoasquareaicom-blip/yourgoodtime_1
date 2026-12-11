<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Shared hosting deployments may have already applied the matching SQL.
        if (Schema::hasTable('website_traffic_stats')) {
            return;
        }

        Schema::create('website_traffic_stats', function (Blueprint $table): void {
            $table->date('visit_date');
            $table->unsignedTinyInteger('visit_hour');
            $table->string('page_name', 40);
            $table->string('device_category', 12);
            $table->unsignedBigInteger('page_views')->default(0);
            $table->unique(
                ['visit_date', 'visit_hour', 'page_name', 'device_category'],
                'website_traffic_stats_bucket_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_traffic_stats');
    }
};
