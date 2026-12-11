<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_email_templates', function (Blueprint $table): void {
            $table->foreignId('sender_id')->nullable()->constrained('customer_email_senders')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customer_email_templates', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('sender_id');
        });
    }
};
