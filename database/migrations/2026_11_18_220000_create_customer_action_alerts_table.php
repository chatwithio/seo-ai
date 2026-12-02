<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_action_alerts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('site_id')->default(0);
            $table->string('operation', 32);
            $table->string('reason', 32);
            $table->string('revision', 64);
            $table->unsignedTinyInteger('failures')->default(0);
            $table->unsignedTinyInteger('mail_attempts')->default(0);
            $table->uuid('lease_id')->nullable();
            $table->dateTime('last_failed_at');
            $table->dateTime('due_at')->nullable()->index();
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'site_id', 'operation']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_action_alerts');
    }
};
