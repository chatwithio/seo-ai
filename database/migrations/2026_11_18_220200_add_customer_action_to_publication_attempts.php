<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_publication_attempts', fn (Blueprint $table) => $table->string('customer_action_reason', 32)->nullable());
    }

    public function down(): void
    {
        Schema::table('content_publication_attempts', fn (Blueprint $table) => $table->dropColumn('customer_action_reason'));
    }
};
