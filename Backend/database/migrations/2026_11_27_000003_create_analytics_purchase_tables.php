<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analytics_purchases', function (Blueprint $table): void {
            $table->string('source', 24);
            $table->unsignedBigInteger('source_id');
            $table->string('client_id', 33)->nullable()->index();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('retry_at')->nullable();
            $table->timestamp('created_at');
            $table->primary(['source', 'source_id']);
        });

        Schema::create('analytics_withdrawals', function (Blueprint $table): void {
            $table->string('client_hash', 64)->primary();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_withdrawals');
        Schema::dropIfExists('analytics_purchases');
    }
};
