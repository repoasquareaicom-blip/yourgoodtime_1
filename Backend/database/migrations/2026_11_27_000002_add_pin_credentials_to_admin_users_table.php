<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_users', function (Blueprint $table): void {
            $table->string('pin_hash')->nullable();
            $table->string('pin_browser_token_hash', 64)->nullable()->unique();
            $table->unsignedTinyInteger('pin_failed_attempts')->default(0);
            $table->string('pin_setup_token_hash', 64)->nullable();
            $table->timestamp('pin_setup_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('admin_users', function (Blueprint $table): void {
            $table->dropUnique(['pin_browser_token_hash']);
            $table->dropColumn(['pin_hash', 'pin_browser_token_hash', 'pin_failed_attempts', 'pin_setup_token_hash', 'pin_setup_expires_at']);
        });
    }
};
