<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_action_alerts', function (Blueprint $table): void {
            $table->dateTime('last_counted_at')->nullable();
            $table->dateTime('sending_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customer_action_alerts', fn (Blueprint $table) => $table->dropColumn(['last_counted_at', 'sending_at']));
    }
};
