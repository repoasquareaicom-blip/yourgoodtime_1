<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_email_templates', function (Blueprint $table): void {
            $table->json('body_styles')->nullable();
        });
        Schema::table('customer_email_messages', function (Blueprint $table): void {
            $table->json('body_styles')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customer_email_messages', function (Blueprint $table): void {
            $table->dropColumn('body_styles');
        });
        Schema::table('customer_email_templates', function (Blueprint $table): void {
            $table->dropColumn('body_styles');
        });
    }
};
