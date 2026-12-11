<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_email_messages', function (Blueprint $table): void {
            $table->id();
            $table->string('sender_email', 254);
            $table->string('sender_name');
            $table->string('recipient_email', 254);
            $table->string('recipient_name')->nullable();
            $table->string('admin_name');
            $table->string('subject', 200);
            $table->text('body');
            $table->timestamp('created_at');
            $table->timestamp('sent_at')->nullable();
            $table->index(['sent_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_email_messages');
    }
};
