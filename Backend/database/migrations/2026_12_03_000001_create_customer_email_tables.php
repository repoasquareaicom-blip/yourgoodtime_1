<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_email_senders', function (Blueprint $table): void {
            $table->id();
            $table->string('email', 254)->unique();
            $table->string('name');
        });

        Schema::create('customer_email_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120)->unique();
            $table->string('subject', 200);
            $table->text('body');
            $table->timestamps();
        });

        DB::table('customer_email_senders')->insert([
            'email' => 'support@yourgoodtime.in',
            'name' => 'Your Good Time Support',
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_email_templates');
        Schema::dropIfExists('customer_email_senders');
    }
};
